<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

use Drupal\content_translate\AI\ContextAwareTranslatorInterface;
use Drupal\content_translate\RateLimitException;
use Drupal\content_translate\TranslatableFieldHelper;
use Drupal\content_translate\TranslationApiException;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Psr\Log\LoggerInterface;

/**
 * The AI translation agent.
 *
 * Orchestrates one translation job (entity + source + target language):
 *
 * 1. Resolve the source language (LanguageDetectionService).
 * 2. Extract segments from the configured fields (SegmentExtractor).
 * 3. Decide per segment whether it needs translation (analyze()): new,
 *    changed since the last AI translation, empty, or an untranslated copy
 *    of the source. Unchanged and human-edited segments are reused.
 * 4. Optionally verify the text really is in the source language.
 * 5. Protect markup, references, URLs and tokens (ContentPreserver).
 * 6. Translate with the configured provider: whole document per request for
 *    context-aware (AI) providers, one string at a time for classic ones.
 * 7. Validate every segment (TranslationValidator) and ask the provider to
 *    repair rejected segments.
 * 8. Store the result for preview (TranslationItemStorage).
 * 9. On approval, write an unpublished draft (DraftTranslationWriter).
 */
class TranslationAgent {

  public const QUEUE = 'content_translate_agent';

  /**
   * Constructs the agent.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LanguageManagerInterface $languageManager,
    protected ConfigFactoryInterface $configFactory,
    protected AgentProviderResolver $providerResolver,
    protected ContentPreserver $preserver,
    protected TranslationValidator $validator,
    protected SegmentExtractor $segmentExtractor,
    protected LanguageDetectionService $languageDetection,
    protected TranslationItemStorage $itemStorage,
    protected DraftTranslationWriter $draftWriter,
    protected ContentTranslationManagerInterface $contentTranslationManager,
    protected TranslatableFieldHelper $fieldHelper,
    protected QueueFactory $queueFactory,
    protected AccountProxyInterface $currentUser,
    protected AccountSwitcherInterface $accountSwitcher,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Gets the agent settings.
   */
  public function getSettings(): ImmutableConfig {
    return $this->configFactory->get('content_translate.agent_settings');
  }

  /**
   * Gets the fields configured for a bundle (empty = all eligible fields).
   *
   * @return string[]
   *   Field names.
   */
  public function getConfiguredFields(string $bundle): array {
    $fields = $this->getSettings()->get('fields') ?: [];
    return array_values(array_filter($fields[$bundle] ?? []));
  }

  /**
   * Lists languages content can be translated into.
   *
   * @param string|null $exclude
   *   A langcode to leave out (usually the source).
   *
   * @return array<string, string>
   *   Language names keyed by langcode, excluding locked languages.
   */
  public function getTargetLanguageOptions(?string $exclude = NULL): array {
    $options = [];
    foreach ($this->languageManager->getLanguages(LanguageInterface::STATE_CONFIGURABLE) as $langcode => $language) {
      if ($langcode !== $exclude) {
        $options[$langcode] = $language->getName();
      }
    }
    return $options;
  }

  /**
   * Works out which segments of a translation need (re)translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $source_langcode
   *   Resolved source langcode.
   * @param string $target_langcode
   *   Target langcode.
   * @param array $options
   *   'force' => TRUE retranslates every segment.
   *
   * @return array
   *   Keys: status (new|partial|outdated|current|empty), exists (bool),
   *   segments, to_translate (segment IDs), reuse (ID => text), reasons
   *   (ID => reason), source_hash.
   */
  public function analyze(ContentEntityInterface $entity, string $source_langcode, string $target_langcode, array $options = []): array {
    $source = $entity->getTranslation($source_langcode);
    $segments = $this->segmentExtractor->extract($source, $this->getConfiguredFields($entity->bundle()));
    $exists = $entity->hasTranslation($target_langcode);

    $result = [
      'status' => 'empty',
      'exists' => $exists,
      'segments' => $segments,
      'to_translate' => [],
      'reuse' => [],
      'reasons' => [],
      'source_hash' => $this->hashSegments($segments),
    ];
    if (!$segments) {
      return $result;
    }

    if (!$exists) {
      $result['to_translate'] = array_keys($segments);
      $result['reasons'] = array_fill_keys(array_keys($segments), 'new translation');
      $result['status'] = 'new';
      return $result;
    }

    // Read the target from its latest revision so that a pending AI draft
    // counts as existing work.
    $target = $this->draftWriter->loadLatestRevision($entity, $target_langcode);
    $target = $target->hasTranslation($target_langcode) ? $target->getTranslation($target_langcode) : $entity->getTranslation($target_langcode);
    $current = $this->segmentExtractor->readValues($target, array_keys($segments));

    $last_saved = $this->itemStorage->loadLatestSaved($entity->getEntityTypeId(), $entity->id(), $target_langcode);
    $history = $last_saved['data']['segments'] ?? [];
    $outdated = $this->contentTranslationManager->getTranslationMetadata($target)->isOutdated();
    $retranslate_outdated = (bool) $this->getSettings()->get('retranslate_outdated');
    $force = !empty($options['force']);

    foreach ($segments as $id => $segment) {
      $existing = $current[$id] ?? NULL;
      $reason = NULL;

      if ($force) {
        $reason = 'forced';
      }
      elseif ($existing === NULL || trim($existing) === '') {
        $reason = 'missing in target';
      }
      elseif (isset($history[$id]['source_hash'])) {
        // The agent translated this segment before. Retranslate only if the
        // source changed; otherwise keep the current value, which may carry
        // human edits made after the draft was saved.
        if ($history[$id]['source_hash'] !== $this->hash($segment['text'])) {
          $reason = 'source changed';
        }
      }
      elseif ($this->looksUntranslated($segment['text'], $existing)) {
        $reason = 'untranslated copy of source';
      }
      elseif ($outdated && $retranslate_outdated) {
        $reason = 'translation flagged as outdated';
      }

      if ($reason === NULL) {
        $result['reuse'][$id] = $existing;
      }
      else {
        $result['to_translate'][] = $id;
        $result['reasons'][$id] = $reason;
      }
    }

    if (!$result['to_translate']) {
      $result['status'] = 'current';
    }
    elseif (count($result['to_translate']) === count($segments)) {
      $result['status'] = 'outdated';
    }
    else {
      $result['status'] = 'partial';
    }
    return $result;
  }

  /**
   * Creates work items, optionally placing them in the background queue.
   *
   * @param string $entity_type_id
   *   Entity type ID.
   * @param array $entity_ids
   *   Entity IDs.
   * @param string $requested_source
   *   Source langcode or 'auto'.
   * @param string[] $target_langcodes
   *   Target langcodes.
   * @param array $options
   *   Job options ('force').
   * @param bool $enqueue
   *   TRUE to add items to the cron queue.
   *
   * @return array{created: int[], duplicates: int}
   *   Created item IDs and the number of pairs skipped because work for
   *   them is already pending.
   */
  public function createItems(string $entity_type_id, array $entity_ids, string $requested_source, array $target_langcodes, array $options = [], bool $enqueue = TRUE): array {
    $created = [];
    $duplicates = 0;
    $queue = $this->queueFactory->get(static::QUEUE);

    foreach ($entity_ids as $entity_id) {
      foreach ($target_langcodes as $target) {
        if ($this->itemStorage->loadActive($entity_type_id, $entity_id, $target)) {
          $duplicates++;
          continue;
        }
        $item_id = $this->itemStorage->create([
          'entity_type' => $entity_type_id,
          'entity_id' => $entity_id,
          'source_langcode' => $requested_source,
          'target_langcode' => $target,
          'provider' => $this->providerResolver->getProviderId(),
          'data' => [
            'requested_source' => $requested_source,
            'options' => $options,
          ],
        ]);
        if ($enqueue) {
          $queue->createItem(['item_id' => $item_id]);
        }
        $created[] = $item_id;
      }
    }

    return ['created' => $created, 'duplicates' => $duplicates];
  }

  /**
   * Processes one queued item. Safe to call from cron, batch or drush.
   *
   * @return string
   *   The resulting item status.
   *
   * @throws \Drupal\content_translate\RateLimitException
   *   Re-thrown so the queue worker can pause; the item is queued again.
   */
  public function processItem(int $item_id): string {
    $item = $this->itemStorage->load($item_id);
    if (!$item) {
      return 'missing';
    }
    if (!$this->itemStorage->transition($item_id, TranslationItemStorage::STATUS_QUEUED, TranslationItemStorage::STATUS_PROCESSING)) {
      // Already handled elsewhere (batch vs. cron) or not queued.
      return $item['status'];
    }

    try {
      $entity = $this->entityTypeManager->getStorage($item['entity_type'])->load($item['entity_id']);
      if (!$entity instanceof ContentEntityInterface || !$entity->isTranslatable()) {
        return $this->finish($item_id, TranslationItemStorage::STATUS_SKIPPED, 'The entity no longer exists or is not translatable.');
      }

      $requested = $item['data']['requested_source'] ?? $item['source_langcode'];
      $source = $this->languageDetection->resolveSourceLangcode($entity, (string) $requested);
      $target = $item['target_langcode'];
      if ($source === NULL) {
        return $this->finish($item_id, TranslationItemStorage::STATUS_SKIPPED, sprintf('The entity has no "%s" version to translate from.', $requested));
      }
      if ($source === $target) {
        return $this->finish($item_id, TranslationItemStorage::STATUS_SKIPPED, 'The target language is the source language.');
      }

      $result = $this->translate($entity, $source, $target, $item['data']['options'] ?? []);
      $data = $item['data'];
      $data['segments'] = $result['segments'];
      $data['warnings'] = $result['warnings'];
      $data['detection'] = $result['detection'];
      $data['analysis_status'] = $result['analysis_status'];
      $data['entity_label'] = $entity->getTranslation($source)->label();

      $this->itemStorage->update($item_id, [
        'source_langcode' => $source,
        'source_hash' => $result['source_hash'],
        'status' => $result['status'],
        'message' => $result['message'],
        'data' => $data,
      ]);

      if ($result['status'] === TranslationItemStorage::STATUS_READY && $this->getSettings()->get('auto_save_draft')) {
        try {
          $this->saveDraft($item_id);
          return TranslationItemStorage::STATUS_SAVED;
        }
        catch (TranslationApiException $e) {
          // Keep the translation available for manual review.
          $this->itemStorage->update($item_id, ['message' => 'Automatic draft save failed: ' . $e->getMessage()]);
        }
      }
      return $result['status'];
    }
    catch (RateLimitException $e) {
      $this->itemStorage->update($item_id, [
        'status' => TranslationItemStorage::STATUS_QUEUED,
        'message' => 'Rate limited by the provider; will retry.',
      ]);
      throw $e;
    }
    catch (\Throwable $e) {
      $this->logger->error('AI translation of item @id failed: @message', [
        '@id' => $item_id,
        '@message' => $e->getMessage(),
      ]);
      return $this->finish($item_id, TranslationItemStorage::STATUS_FAILED, $e->getMessage());
    }
  }

  /**
   * Translates an entity into one language without saving anything.
   *
   * @return array
   *   Keys: status, message, segments, warnings, detection,
   *   analysis_status, source_hash.
   */
  public function translate(ContentEntityInterface $entity, string $source_langcode, string $target_langcode, array $options = []): array {
    $analysis = $this->analyze($entity, $source_langcode, $target_langcode, $options);
    $result = [
      'status' => TranslationItemStorage::STATUS_SKIPPED,
      'message' => '',
      'segments' => [],
      'warnings' => [],
      'detection' => NULL,
      'analysis_status' => $analysis['status'],
      'source_hash' => $analysis['source_hash'],
    ];

    if ($analysis['status'] === 'empty') {
      $result['message'] = 'No translatable text in the configured fields.';
      return $result;
    }
    if ($analysis['status'] === 'current') {
      $result['message'] = 'The translation is up to date; nothing to translate.';
      return $result;
    }

    $to_translate = array_intersect_key($analysis['segments'], array_flip($analysis['to_translate']));

    // Verify the stored source language against the actual text.
    if ($this->getSettings()->get('verify_source_language')) {
      $detection = $this->languageDetection->detect($to_translate);
      $result['detection'] = $detection;
      if ($detection['method'] === 'ai' && $detection['langcode'] && $detection['langcode'] !== $source_langcode && $detection['confidence'] >= 0.75) {
        $message = sprintf('The source text appears to be written in "%s" (confidence %.0f%%), but is stored as "%s".', $detection['langcode'], $detection['confidence'] * 100, $source_langcode);
        if ($this->getSettings()->get('language_mismatch') === 'skip') {
          $result['message'] = $message;
          return $result;
        }
        $result['warnings'][] = $message;
      }
    }

    $context = $this->buildContext($entity->getTranslation($source_langcode), $source_langcode, $target_langcode);
    $translated = $this->translateSegments($to_translate, $source_langcode, $target_langcode, $context);

    $has_errors = FALSE;
    foreach ($analysis['segments'] as $id => $segment) {
      $reused = !isset($to_translate[$id]);
      $entry = [
        'label' => $segment['label'],
        'field' => $segment['field'],
        'is_html' => $segment['is_html'],
        'source' => $segment['text'],
        'source_hash' => $this->hash($segment['text']),
        'reused' => $reused,
        'reason' => $analysis['reasons'][$id] ?? 'unchanged',
        'translation' => $reused ? (string) $analysis['reuse'][$id] : ($translated[$id]['text'] ?? ''),
        'errors' => $reused ? [] : ($translated[$id]['errors'] ?? ['No translation returned.']),
        'warnings' => $reused ? [] : ($translated[$id]['warnings'] ?? []),
      ];
      $has_errors = $has_errors || !empty($entry['errors']);
      $result['segments'][$id] = $entry;
    }

    $result['status'] = $has_errors ? TranslationItemStorage::STATUS_FAILED : TranslationItemStorage::STATUS_READY;
    $result['message'] = $has_errors ? 'Some segments failed validation. Review the details, then retranslate.' : '';
    return $result;
  }

  /**
   * Saves a reviewed item as an unpublished draft translation.
   *
   * @return int|null
   *   The revision ID.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   */
  public function saveDraft(int $item_id): ?int {
    $item = $this->itemStorage->load($item_id);
    if (!$item || $item['status'] !== TranslationItemStorage::STATUS_READY) {
      throw new TranslationApiException('Only items that are ready for review can be saved.');
    }
    $entity = $this->entityTypeManager->getStorage($item['entity_type'])->load($item['entity_id']);
    if (!$entity instanceof ContentEntityInterface || !$entity->hasTranslation($item['source_langcode'])) {
      throw new TranslationApiException('The source content no longer exists.');
    }

    // Refuse stale drafts: the source changed after it was translated.
    $current = $this->segmentExtractor->extract($entity->getTranslation($item['source_langcode']), $this->getConfiguredFields($entity->bundle()));
    if ($this->hashSegments($current) !== $item['source_hash']) {
      throw new TranslationApiException('The source content changed after this translation was made. Retranslate it before saving.');
    }

    $texts = [];
    foreach ($item['data']['segments'] ?? [] as $id => $segment) {
      $texts[$id] = (string) $segment['translation'];
    }

    // Background runs (cron, drush) are anonymous: act as the requester so
    // that revision authorship and workflow permissions are correct.
    $switched = FALSE;
    if ($this->currentUser->isAnonymous() && $item['uid']) {
      $account = $this->entityTypeManager->getStorage('user')->load($item['uid']);
      if ($account) {
        $this->accountSwitcher->switchTo($account);
        $switched = TRUE;
      }
    }

    try {
      $revision_id = $this->draftWriter->write(
        $entity,
        $item['source_langcode'],
        $item['target_langcode'],
        $texts,
        $item['uid'] ?: (int) $this->currentUser->id(),
        $this->providerResolver->getProviderLabel(),
      );
    }
    finally {
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
    }

    $this->itemStorage->update($item_id, [
      'status' => TranslationItemStorage::STATUS_SAVED,
      'revision_id' => $revision_id,
      'message' => '',
    ]);
    $this->logger->info('Saved AI translation draft for @type @id (@source → @target), revision @rev.', [
      '@type' => $item['entity_type'],
      '@id' => $item['entity_id'],
      '@source' => $item['source_langcode'],
      '@target' => $item['target_langcode'],
      '@rev' => $revision_id ?? '-',
    ]);
    return $revision_id;
  }

  /**
   * Retranslates an item immediately, ignoring translation history.
   *
   * @return string
   *   The new item status.
   */
  public function retranslate(int $item_id): string {
    $item = $this->itemStorage->load($item_id);
    if (!$item || $item['status'] === TranslationItemStorage::STATUS_SAVED) {
      throw new TranslationApiException('Saved items cannot be retranslated; start a new job instead.');
    }
    $data = $item['data'];
    $data['options']['force'] = TRUE;
    $data['requested_source'] = $data['requested_source'] ?? $item['source_langcode'];
    $this->itemStorage->update($item_id, [
      'status' => TranslationItemStorage::STATUS_QUEUED,
      'message' => '',
      'data' => $data,
    ]);
    return $this->processItem($item_id);
  }

  /**
   * Discards an item without writing anything.
   */
  public function discard(int $item_id): void {
    $this->itemStorage->update($item_id, [
      'status' => TranslationItemStorage::STATUS_DISCARDED,
    ]);
  }

  /**
   * Protects, translates, validates and repairs a set of segments.
   *
   * @return array<string, array{text: string, errors: string[], warnings: string[]}>
   *   Results keyed by segment ID.
   */
  protected function translateSegments(array $segments, string $source, string $target, array $context): array {
    $protected = [];
    $results = [];
    foreach ($segments as $id => $segment) {
      $protected[$id] = $this->preserver->protect($segment['text'], $segment['is_html']);
      // Nothing human-readable left (e.g. a body holding only a media
      // embed): copy it instead of paying for a provider call.
      $readable = strip_tags((string) preg_replace(ContentPreserver::MARKER_PATTERN, '', $protected[$id]->text));
      if (!preg_match('/\p{L}/u', html_entity_decode($readable, ENT_QUOTES | ENT_HTML5))) {
        $results[$id] = ['text' => $segment['text'], 'errors' => [], 'warnings' => []];
        unset($protected[$id]);
      }
    }

    $pending = $protected;
    $attempts = 1 + max(0, (int) $this->getSettings()->get('repair_attempts'));

    for ($attempt = 1; $attempt <= $attempts && $pending; $attempt++) {
      $raw = $this->callProvider($pending, $segments, $source, $target, $context);
      $rejected = [];

      foreach ($pending as $id => $protected_text) {
        $output = ContentPreserver::normalizeMarkers((string) ($raw[$id] ?? ''));
        $check = $this->validator->validate($protected_text, $output);
        if ($check['errors']) {
          $results[$id] = ['text' => '', 'errors' => $check['errors'], 'warnings' => $check['warnings']];
          $rejected[$id] = $protected_text;
          continue;
        }
        $results[$id] = [
          'text' => $this->preserver->restore($output, $protected_text),
          'errors' => [],
          'warnings' => $check['warnings'],
        ];
      }

      if ($rejected) {
        $problems = [];
        foreach (array_keys($rejected) as $id) {
          $problems[] = $id . ': ' . implode(' ', $results[$id]['errors']);
        }
        $context['instructions'] = trim(($context['instructions'] ?? '') . "\n\nA previous attempt for these segments was rejected by automatic validation:\n" . implode("\n", $problems) . "\nReturn every ⟦CT:n⟧ marker exactly once and keep every HTML tag exactly as in the source.");
      }
      $pending = $rejected;
    }

    return $results;
  }

  /**
   * Sends protected segments to the provider.
   *
   * @param \Drupal\content_translate\Agent\ProtectedText[] $protected
   *   Protected texts keyed by segment ID.
   * @param array $segments
   *   Segment metadata keyed by segment ID.
   *
   * @return array<string, string>
   *   Raw provider output keyed by segment ID.
   */
  protected function callProvider(array $protected, array $segments, string $source, string $target, array $context): array {
    $provider = $this->providerResolver->getProvider();
    $output = [];

    if (!$provider instanceof ContextAwareTranslatorInterface) {
      foreach ($protected as $id => $text) {
        $output[$id] = $provider->translate($text->text, $source, $target, $text->isHtml);
      }
      return $output;
    }

    // Chunk large documents; each chunk still carries the document context.
    $max_chars = max(1000, (int) ($this->getSettings()->get('max_chars_per_request') ?: 12000));
    $chunk = [];
    $size = 0;
    foreach ($protected as $id => $text) {
      $length = mb_strlen($text->text);
      if ($chunk && $size + $length > $max_chars) {
        $output += $provider->translateSegments($chunk, $source, $target, $context);
        $chunk = [];
        $size = 0;
      }
      $chunk[$id] = [
        'text' => $text->text,
        'is_html' => $text->isHtml,
        'label' => $segments[$id]['label'] ?? '',
      ];
      $size += $length;
    }
    if ($chunk) {
      $output += $provider->translateSegments($chunk, $source, $target, $context);
    }
    return $output;
  }

  /**
   * Builds document context for context-aware providers.
   */
  protected function buildContext(ContentEntityInterface $source, string $source_langcode, string $target_langcode): array {
    $bundles = $this->fieldHelper->getBundles($source->getEntityTypeId());
    $settings = $this->getSettings();
    return [
      'entity_type' => (string) $source->getEntityType()->getLabel(),
      'bundle_label' => (string) ($bundles[$source->bundle()] ?? $source->bundle()),
      'title' => (string) $source->label(),
      'site_name' => (string) $this->configFactory->get('system.site')->get('name'),
      'source_language_name' => $this->languageManager->getLanguage($source_langcode)?->getName() ?? $source_langcode,
      'target_language_name' => $this->languageManager->getLanguage($target_langcode)?->getName() ?? $target_langcode,
      'glossary' => $this->parseGlossary((string) $settings->get('glossary'), $target_langcode),
      'instructions' => (string) $settings->get('instructions'),
    ];
  }

  /**
   * Parses the glossary setting for one target language.
   *
   * One rule per line: "term => translation" (all languages),
   * "fr: term => translation" (French only), or "term" (never translate).
   *
   * @return array<int, array{source: string, target: string}>
   *   Glossary entries.
   */
  public function parseGlossary(string $glossary, string $target_langcode): array {
    $entries = [];
    foreach (preg_split('/\R/u', $glossary) ?: [] as $line) {
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      if (preg_match('/^([a-z]{2,3}(?:-[A-Za-z0-9]+)?):\s*(.+)$/u', $line, $m)) {
        if ($m[1] !== $target_langcode) {
          continue;
        }
        $line = $m[2];
      }
      [$term, $translation] = array_map('trim', explode('=>', $line, 2) + [1 => '']);
      if ($term !== '') {
        $entries[] = ['source' => $term, 'target' => $translation !== '' ? $translation : $term];
      }
    }
    return $entries;
  }

  /**
   * Whether a target value is just a copy of the source text.
   */
  protected function looksUntranslated(string $source, string $target): bool {
    $normalize = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)));
    $a = $normalize($source);
    return $a !== '' && $a === $normalize($target) && preg_match('/\p{L}{4,}/u', $a) === 1;
  }

  /**
   * Marks an item as finished with a message.
   */
  protected function finish(int $item_id, string $status, string $message): string {
    $this->itemStorage->update($item_id, ['status' => $status, 'message' => mb_substr($message, 0, 1000)]);
    return $status;
  }

  /**
   * Hashes one segment text.
   */
  protected function hash(string $text): string {
    return hash('sha256', $text);
  }

  /**
   * Hashes the full set of source segments.
   */
  protected function hashSegments(array $segments): string {
    $texts = array_map(static fn (array $segment): string => $segment['text'], $segments);
    ksort($texts);
    return hash('sha256', (string) json_encode($texts, JSON_UNESCAPED_UNICODE));
  }

}

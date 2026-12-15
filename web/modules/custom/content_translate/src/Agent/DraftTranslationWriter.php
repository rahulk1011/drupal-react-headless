<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
use Drupal\content_translate\TranslationApiException;

/**
 * Writes AI translations as unpublished drafts. Never publishes.
 *
 * - Content moderation enabled for the bundle: a new revision in the
 *   workflow's draft state. Content moderation keeps the published revision
 *   live and stores the draft as a pending revision.
 * - No content moderation, new translation, or existing unpublished
 *   translation: saved with status = 0.
 * - No content moderation, existing published translation: saved as a
 *   pending (non-default) revision so the live translation is untouched.
 *   Reviewers find it under the Revisions tab. Enabling content moderation
 *   is strongly recommended for a proper editorial workflow.
 */
class DraftTranslationWriter {

  /**
   * Fields never copied from the source when a translation is created.
   *
   * @var string[]
   */
  protected const NO_SEED_FIELDS = [
    'langcode',
    'default_langcode',
    'status',
    'moderation_state',
    'path',
    'created',
    'changed',
    'uid',
    'revision_uid',
    'revision_log',
    'revision_timestamp',
    'revision_translation_affected',
    'content_translation_source',
    'content_translation_outdated',
    'content_translation_uid',
    'content_translation_status',
    'content_translation_created',
    'content_translation_changed',
  ];

  /**
   * Constructs the writer.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ContentTranslationManagerInterface $contentTranslationManager,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
    protected SegmentExtractor $segmentExtractor,
    protected ?ModerationInformationInterface $moderationInformation = NULL,
  ) {}

  /**
   * Saves translated segments as a draft translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity (any language).
   * @param string $source_langcode
   *   Source langcode.
   * @param string $target_langcode
   *   Target langcode.
   * @param array<string, string> $texts
   *   Final text per segment ID (translated and reused segments).
   * @param int $uid
   *   The user who requested the translation, recorded as revision author.
   * @param string $provider_label
   *   Provider name for the revision log.
   *
   * @return int|null
   *   The saved revision ID, or NULL for non-revisionable entities.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   *   When the entity cannot be stored as a draft.
   */
  public function write(ContentEntityInterface $entity, string $source_langcode, string $target_langcode, array $texts, int $uid, string $provider_label): ?int {
    $entity = $this->loadLatestRevision($entity, $target_langcode);
    $moderated = $this->moderationInformation && $this->moderationInformation->isModeratedEntity($entity);

    if (!$moderated && !$entity instanceof EntityPublishedInterface) {
      throw new TranslationApiException(sprintf('%s entities have no published status and no moderation workflow, so they cannot be saved as drafts.', $entity->getEntityTypeId()));
    }

    $source = $entity->getTranslation($source_langcode);
    $is_new_translation = !$entity->hasTranslation($target_langcode);

    if ($is_new_translation) {
      $translation = $entity->addTranslation($target_langcode);
      $this->seedFromSource($translation, $source);
    }
    else {
      $translation = $entity->getTranslation($target_langcode);
    }

    $was_published = !$is_new_translation
      && $translation instanceof EntityPublishedInterface
      && $translation->isPublished();

    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if ($storage instanceof TranslatableRevisionableStorageInterface && $entity->getEntityType()->isRevisionable()) {
      // Pending revision when a published translation exists and no
      // workflow manages it; otherwise a default revision is fine because
      // the translation itself stays unpublished.
      $default_revision = $moderated || !$was_published;
      $translation = $storage->createRevision($translation, $default_revision);
    }

    $this->segmentExtractor->apply($translation, $source, $texts);

    $metadata = $this->contentTranslationManager->getTranslationMetadata($translation);
    if ($is_new_translation) {
      $metadata->setSource($source_langcode);
      $metadata->setAuthor($this->entityTypeManager->getStorage('user')->load($uid) ?? $this->entityTypeManager->getStorage('user')->load(0));
      $metadata->setCreatedTime($this->time->getRequestTime());
    }
    $metadata->setOutdated(FALSE);

    if ($moderated) {
      $translation->set('moderation_state', $this->getDraftStateId($translation));
    }
    elseif ($translation instanceof EntityPublishedInterface && !$was_published) {
      $translation->setUnpublished();
    }

    if ($translation instanceof RevisionLogInterface) {
      $translation->setRevisionUserId($uid);
      $translation->setRevisionCreationTime($this->time->getRequestTime());
      $translation->setRevisionLogMessage(sprintf('AI translation draft (%s): %s → %s. Pending editorial review.', $provider_label, $source_langcode, $target_langcode));
    }

    $this->validate($translation, $texts);
    $translation->save();

    return $entity->getEntityType()->isRevisionable() ? (int) $translation->getRevisionId() : NULL;
  }

  /**
   * Validates the fields the agent changed (plus entity-level constraints).
   *
   * Entity-level constraints include content moderation's transition check,
   * so a draft is refused when the workflow does not allow it for the user.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   */
  protected function validate(ContentEntityInterface $translation, array $texts): void {
    $touched = [];
    foreach (array_keys($texts) as $segment_id) {
      $touched[] = SegmentExtractor::parseSegmentId((string) $segment_id)[0];
    }
    $touched = array_merge(array_unique($touched), ['moderation_state']);

    $violations = $translation->validate();
    $violations->filterByFields(array_diff(array_keys($translation->getFieldDefinitions()), $touched));
    if (count($violations) === 0) {
      return;
    }
    $messages = [];
    foreach ($violations as $violation) {
      $messages[] = trim($violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage()), ': ');
    }
    throw new TranslationApiException('The draft failed validation: ' . implode('; ', $messages));
  }

  /**
   * Loads the latest revision affecting the target language.
   *
   * Starting from the latest revision avoids silently dropping an earlier
   * pending draft when a newer AI draft is written.
   */
  public function loadLatestRevision(ContentEntityInterface $entity, string $langcode): ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if (!$storage instanceof TranslatableRevisionableStorageInterface || !$entity->getEntityType()->isRevisionable()) {
      return $entity;
    }
    $revision_id = $storage->getLatestTranslationAffectedRevisionId($entity->id(), $langcode)
      ?? $storage->getLatestRevisionId($entity->id());
    if ($revision_id) {
      $revision = $storage->loadRevision($revision_id);
      if ($revision instanceof ContentEntityInterface) {
        return $revision;
      }
    }
    return $entity;
  }

  /**
   * Copies translatable, non-metadata field values from the source.
   *
   * Replaces the classic service's addTranslation($langcode, toArray()),
   * which also copied langcode, status and translation metadata.
   */
  protected function seedFromSource(ContentEntityInterface $translation, ContentEntityInterface $source): void {
    foreach ($translation->getFieldDefinitions() as $name => $definition) {
      if (in_array($name, static::NO_SEED_FIELDS, TRUE)
        || !$definition->isTranslatable()
        || $definition->isComputed()
        || $definition->isReadOnly()) {
        continue;
      }
      $translation->set($name, $source->get($name)->getValue());
    }
  }

  /**
   * Finds the workflow state to use for AI drafts.
   */
  protected function getDraftStateId(ContentEntityInterface $entity): string {
    $configured = (string) ($this->configFactory->get('content_translate.agent_settings')->get('draft_moderation_state') ?: 'draft');
    $workflow = $this->moderationInformation->getWorkflowForEntity($entity);
    $type = $workflow->getTypePlugin();

    if ($type->hasState($configured)) {
      $state = $type->getState($configured);
      if (method_exists($state, 'isPublishedState') && !$state->isPublishedState()) {
        return $configured;
      }
    }
    foreach ($type->getStates() as $state_id => $state) {
      if (method_exists($state, 'isPublishedState') && !$state->isPublishedState() && !$state->isDefaultRevisionState()) {
        return $state_id;
      }
    }
    throw new TranslationApiException(sprintf('Workflow %s has no unpublished state to store AI drafts in.', $workflow->id()));
  }

}

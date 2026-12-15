<?php

declare(strict_types=1);

namespace Drupal\content_translate\Form;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\content_translate\Agent\TranslationAgent;
use Drupal\content_translate\Agent\TranslationItemStorage;
use Drupal\content_translate\TranslationApiException;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Link;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Preview of one AI translation, with save-as-draft / retranslate / discard.
 */
class AgentReviewItemForm extends FormBase {

  /**
   * Constructs the form.
   */
  public function __construct(
    protected TranslationAgent $agent,
    protected TranslationItemStorage $itemStorage,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ContentTranslationManagerInterface $contentTranslationManager,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('content_translate.agent'),
      $container->get('content_translate.agent.item_storage'),
      $container->get('entity_type.manager'),
      $container->get('content_translation.manager'),
      $container->get('language_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'content_translate_agent_review_item_form';
  }

  /**
   * Title callback.
   */
  public function title(int $item_id) {
    $item = $this->itemStorage->load($item_id);
    return $this->t('AI translation #@id: @label', [
      '@id' => $item_id,
      '@label' => $item['data']['entity_label'] ?? '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $item_id = NULL) {
    $item = $item_id ? $this->itemStorage->load($item_id) : NULL;
    if (!$item) {
      throw new NotFoundHttpException();
    }
    $form_state->set('item_id', $item_id);
    $entity = $this->entityTypeManager->getStorage($item['entity_type'])->load($item['entity_id']);

    $summary = [
      $this->t('Content: @link', ['@link' => $entity ? $entity->toLink()->toString() : $item['entity_id']]),
      $this->t('Languages: @source → @target', ['@source' => $item['source_langcode'], '@target' => $item['target_langcode']]),
      $this->t('Status: @status', ['@status' => $item['status']]),
      $this->t('Provider: @provider', ['@provider' => $item['provider']]),
    ];
    if (!empty($item['data']['analysis_status'])) {
      $summary[] = $this->t('Analysis: @status', ['@status' => $item['data']['analysis_status']]);
    }
    if ($item['status'] === TranslationItemStorage::STATUS_SAVED && $item['revision_id'] && $entity) {
      $summary[] = $this->revisionLink($entity, (int) $item['revision_id'], $item['target_langcode']);
    }
    $form['summary'] = [
      '#theme' => 'item_list',
      '#items' => $summary,
    ];

    if ($item['message']) {
      $form['message'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', $item['status'] === TranslationItemStorage::STATUS_FAILED ? 'messages--error' : 'messages--status']],
        'text' => ['#plain_text' => $item['message']],
      ];
    }
    foreach ($item['data']['warnings'] ?? [] as $delta => $warning) {
      $form['warning_' . $delta] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        'text' => ['#plain_text' => $warning],
      ];
    }

    $form['segments'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Field'),
        $this->t('Source (@lang)', ['@lang' => $item['source_langcode']]),
        $this->t('Translation (@lang)', ['@lang' => $item['target_langcode']]),
        $this->t('Notes'),
      ],
      '#empty' => $this->t('No segments.'),
    ];
    foreach ($item['data']['segments'] ?? [] as $id => $segment) {
      $notes = [$segment['reused'] ? $this->t('Reused (@reason)', ['@reason' => $segment['reason']]) : $this->t('Translated (@reason)', ['@reason' => $segment['reason']])];
      foreach ($segment['errors'] ?? [] as $error) {
        $notes[] = $this->t('Error: @e', ['@e' => $error]);
      }
      foreach ($segment['warnings'] ?? [] as $warning) {
        $notes[] = $this->t('Warning: @w', ['@w' => $warning]);
      }
      $form['segments'][$id] = [
        'field' => ['#plain_text' => $segment['label']],
        'source' => $this->renderValue($segment['source'], !empty($segment['is_html'])),
        'translation' => $this->renderValue((string) $segment['translation'], !empty($segment['is_html'])),
        'notes' => ['#theme' => 'item_list', '#items' => $notes],
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    if ($item['status'] === TranslationItemStorage::STATUS_READY) {
      $form['actions']['save'] = [
        '#type' => 'submit',
        '#value' => $this->t('Save as draft'),
        '#button_type' => 'primary',
        '#submit' => ['::submitSave'],
        '#access' => $entity instanceof ContentEntityInterface && $this->canWrite($entity, $item['target_langcode']),
      ];
    }
    if (!in_array($item['status'], [TranslationItemStorage::STATUS_SAVED, TranslationItemStorage::STATUS_PROCESSING], TRUE)) {
      $form['actions']['retranslate'] = [
        '#type' => 'submit',
        '#value' => $this->t('Retranslate'),
        '#submit' => ['::submitRetranslate'],
      ];
    }
    if (in_array($item['status'], [TranslationItemStorage::STATUS_READY, TranslationItemStorage::STATUS_FAILED, TranslationItemStorage::STATUS_QUEUED], TRUE)) {
      $form['actions']['discard'] = [
        '#type' => 'submit',
        '#value' => $this->t('Discard'),
        '#submit' => ['::submitDiscard'],
      ];
    }
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Each button has its own submit handler.
  }

  /**
   * Submit: save as draft.
   */
  public function submitSave(array &$form, FormStateInterface $form_state) {
    $item_id = (int) $form_state->get('item_id');
    $item = $this->itemStorage->load($item_id);
    $entity = $this->entityTypeManager->getStorage($item['entity_type'])->load($item['entity_id']);
    if (!$entity instanceof ContentEntityInterface || !$this->canWrite($entity, $item['target_langcode'])) {
      $this->messenger()->addError($this->t('You are not allowed to create or update this translation.'));
      return;
    }
    try {
      $this->agent->saveDraft($item_id);
      $this->messenger()->addStatus($this->t('The translation was saved as an unpublished draft. Review and publish it from the content edit form.'));
      $form_state->setRedirect('content_translate.agent_review', [], ['query' => ['status' => TranslationItemStorage::STATUS_READY]]);
    }
    catch (TranslationApiException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Submit: retranslate now.
   */
  public function submitRetranslate(array &$form, FormStateInterface $form_state) {
    try {
      $status = $this->agent->retranslate((int) $form_state->get('item_id'));
      $this->messenger()->addStatus($this->t('Retranslated. New status: @status.', ['@status' => $status]));
    }
    catch (TranslationApiException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Submit: discard.
   */
  public function submitDiscard(array &$form, FormStateInterface $form_state) {
    $this->agent->discard((int) $form_state->get('item_id'));
    $this->messenger()->addStatus($this->t('The translation was discarded. Nothing was saved to the content.'));
    $form_state->setRedirect('content_translate.agent_review');
  }

  /**
   * Checks entity and translation access for the current user.
   */
  protected function canWrite(ContentEntityInterface $entity, string $target_langcode): bool {
    $operation = $entity->hasTranslation($target_langcode) ? 'update' : 'create';
    $handler = $this->contentTranslationManager->getTranslationHandler($entity->getEntityTypeId());
    $access = $handler->getTranslationAccess($entity, $operation);
    return $access->isAllowed() && $entity->access('update');
  }

  /**
   * Renders a value as filtered HTML plus its raw source.
   */
  protected function renderValue(string $value, bool $is_html): array {
    if (!$is_html) {
      return ['#plain_text' => $value];
    }
    return [
      'rendered' => ['#markup' => Xss::filterAdmin($value)],
      'raw' => [
        '#type' => 'details',
        '#title' => $this->t('HTML'),
        '#open' => FALSE,
        'code' => ['#markup' => '<pre>' . Html::escape($value) . '</pre>'],
      ],
    ];
  }

  /**
   * Builds a link to the saved draft revision.
   */
  protected function revisionLink(ContentEntityInterface $entity, int $revision_id, string $langcode) {
    $language = $this->languageManager->getLanguage($langcode);
    $options = $language ? ['language' => $language] : [];
    if ($entity->getEntityType()->hasLinkTemplate('revision')) {
      $revision = $this->entityTypeManager->getStorage($entity->getEntityTypeId())->loadRevision($revision_id);
      if ($revision) {
        return Link::fromTextAndUrl($this->t('View draft revision @rid', ['@rid' => $revision_id]), $revision->toUrl('revision', $options))->toString();
      }
    }
    return $this->t('Draft revision: @rid', ['@rid' => $revision_id]);
  }

}

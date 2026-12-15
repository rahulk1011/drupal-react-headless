<?php

declare(strict_types=1);

namespace Drupal\content_translate\Form;

use Drupal\content_translate\Agent\AgentProviderResolver;
use Drupal\content_translate\Agent\LanguageDetectionService;
use Drupal\content_translate\Agent\TranslationAgent;
use Drupal\content_translate\Batch\AgentBatch;
use Drupal\content_translate\TranslatableFieldHelper;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Starts AI translation runs: analyze, queue, or translate now.
 */
class AgentTranslateForm extends FormBase {

  /**
   * Constructs the form.
   */
  public function __construct(
    protected TranslationAgent $agent,
    protected LanguageDetectionService $languageDetection,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TranslatableFieldHelper $fieldHelper,
    protected ContentTranslationManagerInterface $contentTranslationManager,
    protected AgentProviderResolver $providerResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('content_translate.agent'),
      $container->get('content_translate.agent.language_detector'),
      $container->get('entity_type.manager'),
      $container->get('content_translate.field_helper'),
      $container->get('content_translation.manager'),
      $container->get('content_translate.agent.provider_resolver'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'content_translate_agent_translate_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $settings = $this->agent->getSettings();
    $languages = $this->agent->getTargetLanguageOptions();

    if (count($languages) < 2) {
      $this->messenger()->addWarning($this->t('Add a second language before translating content.'));
    }

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('The agent translates the configured fields with %provider, keeps markup, links, media and tokens intact, and skips text that is already translated and unchanged. Results are stored for <a href=":review">review</a> and saved only as unpublished drafts.', [
        '%provider' => $this->providerResolver->getProviderLabel(),
        ':review' => Url::fromRoute('content_translate.agent_review')->toString(),
      ]) . '</p>',
    ];

    $form['source_langcode'] = [
      '#type' => 'select',
      '#title' => $this->t('Source language'),
      '#options' => ['auto' => $this->t("Detect: each item's original language")] + $languages,
      '#default_value' => $settings->get('default_source_langcode') ?: 'auto',
      '#required' => TRUE,
    ];
    $form['target_langcodes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Target languages'),
      '#options' => $languages,
      '#default_value' => $settings->get('default_target_langcodes') ?: [],
      '#required' => TRUE,
    ];

    $bundle_options = [];
    foreach ($this->fieldHelper->getBundles('node') as $bundle => $label) {
      if ($this->contentTranslationManager->isEnabled('node', $bundle)) {
        $bundle_options[$bundle] = $label;
      }
    }
    $form['bundles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Content types'),
      '#description' => $this->t('Fields per content type are chosen on the <a href=":url">agent settings</a> page.', [
        ':url' => Url::fromRoute('content_translate.agent_settings')->toString(),
      ]),
      '#options' => $bundle_options,
      '#default_value' => array_intersect($settings->get('bundles') ?: [], array_keys($bundle_options)),
    ];

    $prefill = $this->getRequest()->query->get('node');
    $default_nodes = [];
    if ($prefill && ctype_digit((string) $prefill)) {
      $node = $this->entityTypeManager->getStorage('node')->load($prefill);
      if ($node) {
        $default_nodes[] = $node;
      }
    }
    $form['nodes'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Only these content items'),
      '#description' => $this->t('Optional. Leave empty to process all items of the selected content types (up to the limit).'),
      '#target_type' => 'node',
      '#tags' => TRUE,
      '#default_value' => $default_nodes,
      '#maxlength' => 2048,
    ];

    $form['options'] = [
      '#type' => 'details',
      '#title' => $this->t('Options'),
      '#open' => FALSE,
    ];
    $form['options']['force'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Retranslate everything, ignoring existing translations and history'),
      '#default_value' => FALSE,
    ];
    $form['options']['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum content items'),
      '#min' => 1,
      '#max' => (int) ($settings->get('batch_limit') ?: 50),
      '#default_value' => (int) ($settings->get('batch_limit') ?: 50),
    ];

    if ($analysis = $form_state->get('analysis')) {
      $form['analysis'] = $this->buildAnalysisTable($analysis);
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['analyze'] = [
      '#type' => 'submit',
      '#value' => $this->t('Analyze (no AI calls)'),
      '#submit' => ['::submitAnalyze'],
    ];
    $form['actions']['queue'] = [
      '#type' => 'submit',
      '#value' => $this->t('Queue for background translation'),
      '#submit' => ['::submitQueue'],
    ];
    $form['actions']['now'] = [
      '#type' => 'submit',
      '#value' => $this->t('Translate now'),
      '#button_type' => 'primary',
      '#submit' => ['::submitNow'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $source = $form_state->getValue('source_langcode');
    $targets = array_filter($form_state->getValue('target_langcodes') ?: []);
    if ($source !== 'auto' && isset($targets[$source])) {
      $form_state->setErrorByName('target_langcodes', $this->t('The target languages cannot include the source language.'));
    }
    if (!array_filter($form_state->getValue('bundles') ?: []) && !$form_state->getValue('nodes')) {
      $form_state->setErrorByName('bundles', $this->t('Select at least one content type or content item.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Each button has its own submit handler.
  }

  /**
   * Submit handler: analyze without calling the provider.
   */
  public function submitAnalyze(array &$form, FormStateInterface $form_state) {
    $storage = $this->entityTypeManager->getStorage('node');
    $rows = [];
    foreach ($storage->loadMultiple($this->collectIds($form_state)) as $entity) {
      if (!$entity instanceof ContentEntityInterface || !$entity->isTranslatable()) {
        continue;
      }
      $source = $this->languageDetection->resolveSourceLangcode($entity, (string) $form_state->getValue('source_langcode'));
      foreach ($this->targets($form_state) as $target) {
        if ($source === NULL) {
          $rows[] = [$entity->label(), '-', $target, (string) $this->t('no version in the source language'), 0, 0];
          continue;
        }
        if ($source === $target) {
          continue;
        }
        $analysis = $this->agent->analyze($entity, $source, $target, ['force' => (bool) $form_state->getValue('force')]);
        $rows[] = [
          $entity->label(),
          $source,
          $target,
          $analysis['status'],
          count($analysis['to_translate']),
          count($analysis['reuse']),
        ];
      }
    }
    $form_state->set('analysis', $rows);
    $form_state->setRebuild();
  }

  /**
   * Submit handler: queue for cron.
   */
  public function submitQueue(array &$form, FormStateInterface $form_state) {
    $result = $this->createItems($form_state, TRUE);
    $this->messenger()->addStatus($this->t('@count translation jobs queued. They run on cron, or immediately with <code>drush queue:run content_translate_agent</code>.', ['@count' => count($result['created'])]));
    $form_state->setRedirect('content_translate.agent_review');
  }

  /**
   * Submit handler: process immediately in a batch.
   */
  public function submitNow(array &$form, FormStateInterface $form_state) {
    $result = $this->createItems($form_state, FALSE);
    if (!$result['created']) {
      return;
    }
    $batch = (new BatchBuilder())
      ->setTitle($this->t('AI translation'))
      ->setInitMessage($this->t('Starting AI translation...'))
      ->setProgressMessage($this->t('Processed @current of @total.'))
      ->setErrorMessage($this->t('An error occurred during AI translation.'))
      ->setFinishCallback([AgentBatch::class, 'finished']);
    foreach ($result['created'] as $item_id) {
      $batch->addOperation([AgentBatch::class, 'process'], [$item_id]);
    }
    batch_set($batch->toArray());
    $form_state->setRedirect('content_translate.agent_review');
  }

  /**
   * Creates items for the selected content and languages.
   */
  protected function createItems(FormStateInterface $form_state, bool $enqueue): array {
    $ids = $this->collectIds($form_state);
    if (!$ids) {
      $this->messenger()->addWarning($this->t('No matching content found.'));
      return ['created' => [], 'duplicates' => 0];
    }
    $result = $this->agent->createItems(
      'node',
      $ids,
      (string) $form_state->getValue('source_langcode'),
      $this->targets($form_state),
      ['force' => (bool) $form_state->getValue('force')],
      $enqueue,
    );
    if ($result['duplicates']) {
      $this->messenger()->addWarning($this->t('@count item/language pairs were skipped because a translation for them is already queued or awaiting review.', ['@count' => $result['duplicates']]));
    }
    return $result;
  }

  /**
   * Collects node IDs from the form, honouring access and the limit.
   *
   * @return int[]
   *   Node IDs.
   */
  protected function collectIds(FormStateInterface $form_state): array {
    $limit = max(1, min((int) $form_state->getValue('limit'), (int) ($this->agent->getSettings()->get('batch_limit') ?: 50)));
    $bundles = array_values(array_filter($form_state->getValue('bundles') ?: []));

    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->sort('nid')
      ->range(0, $limit);

    $selected = array_filter(array_map(
      static fn ($value) => is_array($value) ? ($value['target_id'] ?? NULL) : $value,
      (array) ($form_state->getValue('nodes') ?: [])
    ));
    if ($selected) {
      $query->condition('nid', $selected, 'IN');
    }
    elseif ($bundles) {
      $query->condition('type', $bundles, 'IN');
    }
    else {
      return [];
    }
    return array_values(array_map('intval', $query->execute()));
  }

  /**
   * Gets selected target langcodes.
   *
   * @return string[]
   *   Langcodes.
   */
  protected function targets(FormStateInterface $form_state): array {
    return array_values(array_filter($form_state->getValue('target_langcodes') ?: []));
  }

  /**
   * Builds the analysis result table.
   */
  protected function buildAnalysisTable(array $rows): array {
    return [
      '#type' => 'details',
      '#title' => $this->t('Analysis'),
      '#open' => TRUE,
      '#weight' => 90,
      'help' => [
        '#markup' => '<p>' . $this->t('<em>new</em>: no translation yet. <em>partial</em>: only changed or untranslated parts will be sent. <em>outdated</em>: every part needs translation. <em>current</em>: nothing to do, will be skipped.') . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Content'),
          $this->t('From'),
          $this->t('To'),
          $this->t('Status'),
          $this->t('Segments to translate'),
          $this->t('Segments reused'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No matching content.'),
      ],
    ];
  }

}

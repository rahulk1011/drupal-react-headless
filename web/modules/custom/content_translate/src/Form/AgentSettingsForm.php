<?php

declare(strict_types=1);

namespace Drupal\content_translate\Form;

use Drupal\content_translate\Agent\AgentProviderResolver;
use Drupal\content_translate\TranslatableFieldHelper;
use Drupal\content_translate\TranslatorPluginManager;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configuration for the AI translation agent.
 *
 * Stored in content_translate.agent_settings. Provider credentials are
 * stored where the classic settings form keeps them
 * (content_translate.settings:translators.<id>), but this form never
 * changes the classic batch's active_translator.
 */
class AgentSettingsForm extends ConfigFormBase {

  /**
   * Constructs the form.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected TranslatorPluginManager $pluginManager,
    protected AgentProviderResolver $providerResolver,
    protected LanguageManagerInterface $languageManager,
    protected TranslatableFieldHelper $fieldHelper,
    protected ContentTranslationManagerInterface $contentTranslationManager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('plugin.manager.content_translate_translator'),
      $container->get('content_translate.agent.provider_resolver'),
      $container->get('language_manager'),
      $container->get('content_translate.field_helper'),
      $container->get('content_translation.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'content_translate_agent_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['content_translate.agent_settings', 'content_translate.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('content_translate.agent_settings');
    $provider_id = $form_state->getValue('provider', $config->get('provider') ?: 'claude');

    // Provider.
    $form['provider_wrapper'] = [
      '#type' => 'details',
      '#title' => $this->t('AI provider'),
      '#open' => TRUE,
    ];
    $form['provider_wrapper']['provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Provider used by the agent'),
      '#description' => $this->t('Context-aware (AI) providers translate a whole content item per request. Other providers are called one text at a time. This choice does not affect the classic "Translate content" batch.'),
      '#options' => $this->providerResolver->getProviderOptions(),
      '#default_value' => $provider_id,
      '#required' => TRUE,
      '#ajax' => [
        'callback' => '::ajaxProviderSettings',
        'wrapper' => 'agent-provider-settings',
      ],
    ];
    $form['provider_wrapper']['provider_settings'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['id' => 'agent-provider-settings'],
    ];
    if ($provider_id && $this->pluginManager->hasDefinition($provider_id)) {
      $plugin = $this->pluginManager->createInstance($provider_id);
      $stored = $this->config('content_translate.settings')->get('translators.' . $provider_id) ?: [];
      $form['provider_wrapper']['provider_settings'] += $plugin->buildConfigurationForm([], $stored);
    }

    // Languages.
    $language_options = [];
    foreach ($this->languageManager->getLanguages(LanguageInterface::STATE_CONFIGURABLE) as $langcode => $language) {
      $language_options[$langcode] = $language->getName();
    }
    $form['languages'] = [
      '#type' => 'details',
      '#title' => $this->t('Languages'),
      '#open' => TRUE,
    ];
    $form['languages']['default_source_langcode'] = [
      '#type' => 'select',
      '#title' => $this->t('Default source language'),
      '#options' => ['auto' => $this->t("Detect: each item's original language")] + $language_options,
      '#default_value' => $config->get('default_source_langcode') ?: 'auto',
    ];
    $form['languages']['default_target_langcodes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Default target languages'),
      '#options' => $language_options,
      '#default_value' => $config->get('default_target_langcodes') ?: [],
    ];

    // Content types and fields.
    $form['content'] = [
      '#type' => 'details',
      '#title' => $this->t('Content types and fields'),
      '#open' => TRUE,
      '#description' => $this->t('Only content types with translation enabled at <a href=":url">Content language and translation</a> can be translated.', [
        ':url' => Url::fromRoute('language.content_settings_page')->toString(),
      ]),
    ];
    $bundle_options = [];
    foreach ($this->fieldHelper->getBundles('node') as $bundle => $label) {
      $enabled = $this->contentTranslationManager->isEnabled('node', $bundle);
      $bundle_options[$bundle] = $enabled ? $label : $this->t('@label (translation not enabled)', ['@label' => $label]);
    }
    $form['content']['bundles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Content types'),
      '#options' => $bundle_options,
      '#default_value' => $config->get('bundles') ?: [],
    ];
    $stored_fields = $config->get('fields') ?: [];
    $form['content']['fields'] = ['#tree' => TRUE];
    foreach (array_keys($bundle_options) as $bundle) {
      $field_options = [];
      foreach ($this->fieldHelper->getAgentFieldMap('node', $bundle) as $field_name => $info) {
        $field_options[$field_name] = $this->t('@label (@name, @type)', [
          '@label' => $info['label'],
          '@name' => $field_name,
          '@type' => $info['type'],
        ]);
      }
      $form['content']['fields'][$bundle] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Fields to translate: @bundle', ['@bundle' => strip_tags((string) $bundle_options[$bundle])]),
        '#description' => $field_options
          ? $this->t('Leave all unchecked to translate every eligible field. Only fields marked translatable are listed; entity references, files and media are never sent and are copied from the source.')
          : $this->t('No translatable text fields. Mark fields as translatable on the content language settings page.'),
        '#options' => $field_options,
        '#default_value' => $stored_fields[$bundle] ?? [],
        '#states' => [
          'visible' => [
            ':input[name="bundles[' . $bundle . ']"]' => ['checked' => TRUE],
          ],
        ],
      ];
    }

    // Behaviour.
    $form['behaviour'] = [
      '#type' => 'details',
      '#title' => $this->t('Agent behaviour'),
      '#open' => TRUE,
    ];
    $form['behaviour']['verify_source_language'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Verify the source language with the provider before translating'),
      '#description' => $this->t('Costs one small extra request per item. Catches content stored under the wrong language.'),
      '#default_value' => $config->get('verify_source_language'),
    ];
    $form['behaviour']['language_mismatch'] = [
      '#type' => 'radios',
      '#title' => $this->t('When the source text is in a different language than stored'),
      '#options' => [
        'warn' => $this->t('Translate anyway and show a warning on the preview'),
        'skip' => $this->t('Skip the item'),
      ],
      '#default_value' => $config->get('language_mismatch') ?: 'warn',
      '#states' => [
        'visible' => [':input[name="verify_source_language"]' => ['checked' => TRUE]],
      ],
    ];
    $form['behaviour']['retranslate_outdated'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Retranslate translations flagged as outdated'),
      '#description' => $this->t('Applies to translations the agent has no history for (manual or classic batch translations) that an editor flagged "needs update". Segments the agent translated before are always retranslated only when their source text changed.'),
      '#default_value' => $config->get('retranslate_outdated'),
    ];
    $form['behaviour']['auto_save_draft'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Save background results as drafts without manual preview'),
      '#description' => $this->t('Drafts are always unpublished; this only skips the preview step for queued items.'),
      '#default_value' => $config->get('auto_save_draft'),
    ];
    $form['behaviour']['draft_moderation_state'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Moderation state for drafts'),
      '#description' => $this->t('Used when content moderation applies to the content type. Must be an unpublished state; if it is not, the first unpublished non-default state of the workflow is used.'),
      '#default_value' => $config->get('draft_moderation_state') ?: 'draft',
      '#size' => 30,
    ];
    $form['behaviour']['max_chars_per_request'] = [
      '#type' => 'number',
      '#title' => $this->t('Characters per request'),
      '#description' => $this->t('Long content is split into several requests of about this size. Each request still includes the document context.'),
      '#min' => 1000,
      '#max' => 200000,
      '#default_value' => $config->get('max_chars_per_request') ?: 12000,
    ];
    $form['behaviour']['repair_attempts'] = [
      '#type' => 'number',
      '#title' => $this->t('Repair attempts'),
      '#description' => $this->t('How often segments rejected by validation (lost markup, links or tokens) are sent back for correction.'),
      '#min' => 0,
      '#max' => 3,
      '#default_value' => $config->get('repair_attempts') ?? 1,
    ];
    $form['behaviour']['batch_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum items per run'),
      '#description' => $this->t('Safety limit on how many content items one run may queue, to keep costs predictable.'),
      '#min' => 1,
      '#max' => 5000,
      '#default_value' => $config->get('batch_limit') ?: 50,
    ];

    // Prompt.
    $form['prompt'] = [
      '#type' => 'details',
      '#title' => $this->t('Terminology and style'),
      '#open' => FALSE,
    ];
    $form['prompt']['glossary'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Glossary'),
      '#description' => $this->t('One rule per line. <code>term => translation</code> for all languages, <code>fr: term => translation</code> for one language, or just <code>term</code> to never translate it. Lines starting with # are ignored.'),
      '#default_value' => $config->get('glossary'),
      '#rows' => 6,
    ];
    $form['prompt']['instructions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Style instructions'),
      '#description' => $this->t('E.g. "Use informal address (tu/du). Keep sentences short. Audience: hospital patients."'),
      '#default_value' => $config->get('instructions'),
      '#rows' => 4,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Ajax callback: provider settings.
   */
  public function ajaxProviderSettings(array &$form, FormStateInterface $form_state) {
    return $form['provider_wrapper']['provider_settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    $source = $form_state->getValue('default_source_langcode');
    $targets = array_filter($form_state->getValue('default_target_langcodes') ?: []);
    if ($source !== 'auto' && isset($targets[$source])) {
      $form_state->setErrorByName('default_target_langcodes', $this->t('The default target languages cannot include the default source language.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $provider_id = $form_state->getValue('provider');

    $fields = [];
    foreach ($form_state->getValue('fields') ?: [] as $bundle => $values) {
      $selected = array_values(array_filter($values ?: []));
      if ($selected) {
        $fields[$bundle] = $selected;
      }
    }

    $this->config('content_translate.agent_settings')
      ->set('provider', $provider_id)
      ->set('default_source_langcode', $form_state->getValue('default_source_langcode'))
      ->set('default_target_langcodes', array_values(array_filter($form_state->getValue('default_target_langcodes') ?: [])))
      ->set('bundles', array_values(array_filter($form_state->getValue('bundles') ?: [])))
      ->set('fields', $fields)
      ->set('verify_source_language', (bool) $form_state->getValue('verify_source_language'))
      ->set('language_mismatch', $form_state->getValue('language_mismatch') ?: 'warn')
      ->set('retranslate_outdated', (bool) $form_state->getValue('retranslate_outdated'))
      ->set('auto_save_draft', (bool) $form_state->getValue('auto_save_draft'))
      ->set('draft_moderation_state', trim((string) $form_state->getValue('draft_moderation_state')) ?: 'draft')
      ->set('max_chars_per_request', (int) $form_state->getValue('max_chars_per_request'))
      ->set('repair_attempts', (int) $form_state->getValue('repair_attempts'))
      ->set('batch_limit', (int) $form_state->getValue('batch_limit'))
      ->set('glossary', (string) $form_state->getValue('glossary'))
      ->set('instructions', (string) $form_state->getValue('instructions'))
      ->save();

    if ($provider_id && $this->pluginManager->hasDefinition($provider_id)) {
      $settings = $this->config('content_translate.settings');
      $plugin = $this->pluginManager->createInstance($provider_id);
      $stored = $settings->get('translators.' . $provider_id) ?: [];
      $submitted = $form_state->getValue('provider_settings') ?: [];
      $settings->set('translators.' . $provider_id, AgentProviderResolver::mergeSecrets($plugin, $submitted, $stored))->save();
    }

    parent::submitForm($form, $form_state);
  }

}

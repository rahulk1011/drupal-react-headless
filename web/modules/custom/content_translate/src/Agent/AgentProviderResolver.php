<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

use Drupal\content_translate\AI\ContextAwareTranslatorInterface;
use Drupal\content_translate\AI\LanguageDetectorInterface;
use Drupal\content_translate\SecretAwareTranslatorInterface;
use Drupal\content_translate\TranslatorInterface;
use Drupal\content_translate\TranslatorPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Resolves which provider plugin the AI agent uses.
 *
 * The agent's provider is configured separately from the classic batch's
 * 'active_translator', so enabling the agent never changes how the existing
 * "Translate content" batch behaves. Any plugin of the existing
 * ContentTranslateTranslator type can be chosen; plugins implementing
 * ContextAwareTranslatorInterface get whole-document requests, others are
 * called one segment at a time through TranslatorInterface::translate().
 */
class AgentProviderResolver {

  use StringTranslationTrait;

  /**
   * Static cache of the instantiated provider.
   */
  protected ?TranslatorInterface $provider = NULL;

  /**
   * Constructs the resolver.
   */
  public function __construct(
    protected TranslatorPluginManager $pluginManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Gets the configured agent provider ID.
   */
  public function getProviderId(): string {
    return (string) ($this->configFactory->get('content_translate.agent_settings')->get('provider') ?: 'claude');
  }

  /**
   * Gets the agent provider instance.
   */
  public function getProvider(): TranslatorInterface {
    if ($this->provider === NULL) {
      $this->provider = $this->pluginManager->createInstance($this->getProviderId());
    }
    return $this->provider;
  }

  /**
   * Gets the human-readable label of the agent provider.
   */
  public function getProviderLabel(): string {
    $definition = $this->pluginManager->getDefinition($this->getProviderId(), FALSE);
    return $definition ? (string) $definition['label'] : $this->getProviderId();
  }

  /**
   * Gets provider options for a select list, flagging AI-capable plugins.
   *
   * @return array<string, string>
   *   Labels keyed by plugin ID.
   */
  public function getProviderOptions(): array {
    $options = [];
    foreach ($this->pluginManager->getDefinitions() as $id => $definition) {
      $label = (string) $definition['label'];
      if (is_subclass_of($definition['class'], ContextAwareTranslatorInterface::class)) {
        $label .= ' — ' . $this->t('AI, context-aware');
      }
      $options[$id] = $label;
    }
    return $options;
  }

  /**
   * Whether the provider translates whole documents with context.
   */
  public function isContextAware(?TranslatorInterface $provider = NULL): bool {
    return ($provider ?? $this->getProvider()) instanceof ContextAwareTranslatorInterface;
  }

  /**
   * Whether the provider can detect languages.
   */
  public function canDetectLanguage(?TranslatorInterface $provider = NULL): bool {
    return ($provider ?? $this->getProvider()) instanceof LanguageDetectorInterface;
  }

  /**
   * Keeps stored secrets when a password field was submitted empty.
   *
   * Shared by the classic settings form and the agent settings form.
   *
   * @param object $plugin
   *   The provider plugin.
   * @param array $submitted
   *   Submitted provider settings.
   * @param array $stored
   *   Currently stored provider settings.
   *
   * @return array
   *   Settings to save.
   */
  public static function mergeSecrets(object $plugin, array $submitted, array $stored): array {
    if ($plugin instanceof SecretAwareTranslatorInterface) {
      foreach ($plugin->getSecretConfigKeys() as $key) {
        if (($submitted[$key] ?? '') === '' && !empty($stored[$key])) {
          $submitted[$key] = $stored[$key];
        }
      }
    }
    return $submitted;
  }

}

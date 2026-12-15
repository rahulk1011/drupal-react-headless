<?php

declare(strict_types=1);

namespace Drupal\content_translate_test\Plugin\ContentTranslateTranslator;

use Drupal\content_translate\AI\ContextAwareTranslatorInterface;
use Drupal\content_translate\TranslatorPluginBase;

/**
 * Deterministic fake AI provider: upper-cases text, keeps tags and markers.
 *
 * Every call is logged to state so tests can assert which segments were
 * sent. Setting state 'content_translate_test.drop_markers' simulates a
 * provider that loses protected values.
 *
 * @ContentTranslateTranslator(
 *   id = "fake_ai",
 *   label = @Translation("Fake AI (tests)"),
 *   description = @Translation("Test-only provider.")
 * )
 */
class FakeAiTranslator extends TranslatorPluginBase implements ContextAwareTranslatorInterface {

  /**
   * {@inheritdoc}
   */
  public function translate($text, $source_langcode, $target_langcode, $is_html = FALSE) {
    return $this->fake((string) $text);
  }

  /**
   * {@inheritdoc}
   */
  public function translateSegments(array $segments, string $source_langcode, string $target_langcode, array $context = []): array {
    $state = \Drupal::state();
    $calls = $state->get('content_translate_test.calls', []);
    $calls[] = array_map('strval', array_keys($segments));
    $state->set('content_translate_test.calls', $calls);

    $output = [];
    foreach ($segments as $id => $segment) {
      $text = $this->fake($segment['text']);
      if ($state->get('content_translate_test.drop_markers')) {
        $text = (string) preg_replace('/⟦CT:\d+⟧/u', '', $text);
      }
      $output[$id] = $text;
    }
    return $output;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, array $current_config) {
    return $form;
  }

  /**
   * Upper-cases everything except tags and markers.
   */
  protected function fake(string $text): string {
    $parts = preg_split('/(<[^>]*>|⟦CT:\d+⟧)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    foreach ($parts as $i => $part) {
      if (!str_starts_with($part, '<') && !str_starts_with($part, '⟦')) {
        $parts[$i] = mb_strtoupper($part);
      }
    }
    return implode('', $parts);
  }

}

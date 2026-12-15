<?php

declare(strict_types=1);

namespace Drupal\content_translate\AI;

/**
 * Optional interface for providers that can identify the language of text.
 */
interface LanguageDetectorInterface {

  /**
   * Detects the language of a text sample.
   *
   * @param string $text
   *   Plain text sample (HTML already stripped).
   * @param string[] $candidate_langcodes
   *   Language codes configured on the site. The provider must answer with
   *   one of them, or 'und' when the language is not among them.
   *
   * @return array{langcode: string, confidence: float}
   *   The detected language code and a confidence between 0 and 1.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   */
  public function detectLanguage(string $text, array $candidate_langcodes): array;

}

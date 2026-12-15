<?php

declare(strict_types=1);

namespace Drupal\content_translate\AI;

use Drupal\content_translate\TranslatorInterface;

/**
 * Optional interface for AI providers that translate a whole entity at once.
 *
 * Classic providers (LibreTranslate, DeepL...) only implement
 * TranslatorInterface::translate() and are called one string at a time.
 * Providers that also implement this interface receive every segment of a
 * content item in a single request together with document context, which
 * gives consistent terminology across title, body, summary and link texts.
 *
 * Segment text handed to this method has already been protected by
 * \Drupal\content_translate\Agent\ContentPreserver: URLs, entity/media
 * references, tokens and placeholders are replaced by opaque markers such as
 * "⟦CT:3⟧" that must come back unchanged.
 */
interface ContextAwareTranslatorInterface extends TranslatorInterface {

  /**
   * Translates a set of segments that belong to one content item.
   *
   * @param array<string, array{text: string, is_html: bool, label?: string}> $segments
   *   Segments keyed by a stable segment ID.
   * @param string $source_langcode
   *   Source language code.
   * @param string $target_langcode
   *   Target language code.
   * @param array $context
   *   Document context. Known keys: entity_type, bundle_label, title,
   *   site_name, source_language_name, target_language_name, glossary (list
   *   of ['source' => string, 'target' => string]), instructions.
   *
   * @return array<string, string>
   *   Translated text keyed by the same segment IDs.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   */
  public function translateSegments(array $segments, string $source_langcode, string $target_langcode, array $context = []): array;

}

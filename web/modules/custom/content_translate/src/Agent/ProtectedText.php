<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

/**
 * Value object: text with non-translatable parts replaced by markers.
 */
final class ProtectedText {

  /**
   * Constructs the value object.
   *
   * @param string $text
   *   The text to send to the provider, containing markers.
   * @param array<string, string> $placeholders
   *   Map of marker => original string.
   * @param bool $isHtml
   *   Whether the text is HTML.
   */
  public function __construct(
    public readonly string $text,
    public readonly array $placeholders,
    public readonly bool $isHtml,
  ) {}

}

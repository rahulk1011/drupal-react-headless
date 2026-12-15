<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

/**
 * Shields non-translatable parts of a string from the translation provider.
 *
 * Everything that must survive translation byte-for-byte is swapped for an
 * opaque marker ("⟦CT:12⟧") before the text leaves Drupal, and swapped back
 * afterwards:
 *
 * - Values of non-translatable HTML attributes: href, src, data-entity-uuid,
 *   data-entity-type, data-entity-substitution, class, style, id... This
 *   keeps links, linkit entity links, <drupal-media> and <drupal-entity>
 *   embeds intact while leaving the tag itself visible as context.
 * - Content of <code>, <pre>, <script>, <style>, <kbd>, <samp> and HTML
 *   comments.
 * - URLs and e-mail addresses in text.
 * - Drupal tokens ([node:title]), Twig ({{ x }}, {% x %}), ICU/brace
 *   placeholders ({count}) and t() placeholders (@name, %name, :url).
 *
 * Human-readable attributes (alt, title, aria-label, placeholder,
 * data-caption) stay translatable; tokens and URLs inside them are still
 * protected.
 *
 * This class has no Drupal dependencies so it can be unit tested in
 * isolation and reused by any provider plugin.
 */
class ContentPreserver {

  /**
   * Prefix of every marker. Kept short so it costs few tokens.
   */
  public const MARKER_PATTERN = '/⟦\s*CT\s*:\s*(\d+)\s*⟧/u';

  /**
   * Attributes whose values are human-readable and must be translated.
   *
   * @var string[]
   */
  protected const TRANSLATABLE_ATTRIBUTES = [
    'alt',
    'title',
    'aria-label',
    'aria-description',
    'placeholder',
    'data-caption',
    'summary',
  ];

  /**
   * Elements whose entire content is never translated.
   *
   * @var string[]
   */
  protected const RAW_ELEMENTS = ['code', 'pre', 'script', 'style', 'kbd', 'samp', 'var'];

  /**
   * Text-level patterns that are never translated, in priority order.
   *
   * @var string[]
   */
  protected const TEXT_PATTERNS = [
    // Twig expressions, statements and comments.
    '/\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}/su',
    // Drupal tokens: [node:title], [site:url], [node:field_x:entity:name].
    '/\[[a-z0-9_-]+(?::[^\[\]\s]+)+\]/iu',
    // URLs.
    '/\b(?:https?|ftp):\/\/[^\s<>"\'⟦⟧]+|\bwww\.[^\s<>"\'⟦⟧]+/iu',
    // E-mail addresses.
    '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu',
    // ICU / brace placeholders: {count}, {user.name}.
    '/\{[A-Za-z0-9_.]+\}/u',
    // Drupal t() placeholders: @count, %name, :url (not inside words).
    '/(?<![\w@%:\/.&])[@%:][A-Za-z_][A-Za-z0-9_]*/u',
  ];

  /**
   * The marker map built by the current protect() call.
   *
   * @var array<string, string>
   */
  protected array $map = [];

  /**
   * Marker counter for the current protect() call.
   */
  protected int $counter = 0;

  /**
   * Protects a string before translation.
   *
   * @param string $text
   *   The source text.
   * @param bool $is_html
   *   Whether the text is HTML (formatted text field) or plain text.
   *
   * @return \Drupal\content_translate\Agent\ProtectedText
   *   The protected text and its marker map.
   */
  public function protect(string $text, bool $is_html): ProtectedText {
    $this->map = [];
    $this->counter = 0;

    $protected = $is_html ? $this->protectHtml($text) : $this->protectPlainText($text);

    return new ProtectedText($protected, $this->map, $is_html);
  }

  /**
   * Restores protected parts into a translated string.
   *
   * @param string $translated
   *   The translated text containing markers.
   * @param \Drupal\content_translate\Agent\ProtectedText $protected
   *   The protected source, providing the marker map.
   *
   * @return string
   *   The translated text with original values restored.
   */
  public function restore(string $translated, ProtectedText $protected): string {
    return strtr(static::normalizeMarkers($translated), $protected->placeholders);
  }

  /**
   * Normalizes markers that a provider returned with extra whitespace.
   *
   * @param string $text
   *   Provider output.
   *
   * @return string
   *   Text in which every marker has the canonical "⟦CT:n⟧" form.
   */
  public static function normalizeMarkers(string $text): string {
    return (string) preg_replace(static::MARKER_PATTERN, '⟦CT:$1⟧', $text);
  }

  /**
   * Protects an HTML fragment.
   */
  protected function protectHtml(string $html): string {
    $parts = preg_split('/(<!--.*?-->|<[^>]*>)/su', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    if ($parts === FALSE) {
      return $this->protectPlainText($html);
    }

    $output = '';
    // Name of the raw element we are inside, and the content gathered so far.
    $raw_element = NULL;
    $raw_buffer = '';

    foreach ($parts as $part) {
      $is_tag = str_starts_with($part, '<');

      if ($raw_element !== NULL) {
        if ($is_tag && preg_match('/^<\/\s*' . preg_quote($raw_element, '/') . '\s*>$/iu', $part)) {
          if ($raw_buffer !== '') {
            $output .= $this->marker($raw_buffer);
          }
          $output .= $part;
          $raw_element = NULL;
          $raw_buffer = '';
        }
        else {
          $raw_buffer .= $part;
        }
        continue;
      }

      if (!$is_tag) {
        $output .= $this->protectPlainText($part);
        continue;
      }

      if (str_starts_with($part, '<!--')) {
        $output .= $this->marker($part);
        continue;
      }

      if (preg_match('/^<\s*([a-zA-Z][a-zA-Z0-9:-]*)/u', $part, $m)) {
        $tag_name = strtolower($m[1]);
        $output .= $this->protectTag($part, $m[0]);
        if (in_array($tag_name, static::RAW_ELEMENTS, TRUE) && !str_ends_with(rtrim($part, '> '), '/')) {
          $raw_element = $tag_name;
        }
        continue;
      }

      // Closing tags, doctype and anything else: keep as is.
      $output .= $part;
    }

    // Unclosed raw element: protect whatever was collected.
    if ($raw_element !== NULL && $raw_buffer !== '') {
      $output .= $this->marker($raw_buffer);
    }

    return $output;
  }

  /**
   * Protects attribute values inside one start tag.
   *
   * @param string $tag
   *   The complete start tag, e.g. '<a href="/node/1" title="Read">'.
   * @param string $opening
   *   The matched '<name' prefix.
   */
  protected function protectTag(string $tag, string $opening): string {
    $rest = substr($tag, strlen($opening));

    $rest = preg_replace_callback(
      '/([^\s=\/>"\']+)(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'>]+)/u',
      function (array $m): string {
        $name = strtolower($m[1]);
        $raw_value = $m[3];
        $quote = '';
        if ($raw_value[0] === '"' || $raw_value[0] === "'") {
          $quote = $raw_value[0];
          $value = substr($raw_value, 1, -1);
        }
        else {
          $value = $raw_value;
        }

        if ($value === '') {
          return $m[0];
        }

        $value = in_array($name, static::TRANSLATABLE_ATTRIBUTES, TRUE)
          ? $this->protectPlainText($value)
          : $this->marker($value);

        return $m[1] . $m[2] . $quote . $value . $quote;
      },
      $rest
    );

    return $opening . $rest;
  }

  /**
   * Protects URLs, tokens and placeholders in a plain text string.
   */
  protected function protectPlainText(string $text): string {
    foreach (static::TEXT_PATTERNS as $pattern) {
      $text = (string) preg_replace_callback($pattern, fn (array $m): string => $this->marker($m[0]), $text);
    }
    return $text;
  }

  /**
   * Registers an original value and returns its marker.
   */
  protected function marker(string $original): string {
    $marker = '⟦CT:' . $this->counter++ . '⟧';
    $this->map[$marker] = $original;
    return $marker;
  }

}

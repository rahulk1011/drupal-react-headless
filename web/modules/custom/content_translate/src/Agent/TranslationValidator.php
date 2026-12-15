<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

/**
 * Checks a provider response before it is allowed anywhere near an entity.
 *
 * Errors block the segment (it is retried once by the agent, then reported).
 * Warnings are shown to the reviewer on the preview screen.
 */
class TranslationValidator {

  /**
   * Validates one translated segment.
   *
   * @param \Drupal\content_translate\Agent\ProtectedText $source
   *   The protected source text that was sent to the provider.
   * @param string $translated
   *   The provider output, markers normalized, not yet restored.
   *
   * @return array{errors: string[], warnings: string[]}
   *   Validation messages.
   */
  public function validate(ProtectedText $source, string $translated): array {
    $errors = [];
    $warnings = [];

    if (trim($translated) === '' && trim(strip_tags($source->text)) !== '') {
      $errors[] = 'The provider returned an empty translation.';
      return ['errors' => $errors, 'warnings' => $warnings];
    }

    // Every protected value must come back exactly once.
    preg_match_all(ContentPreserver::MARKER_PATTERN, $translated, $matches);
    $found = array_count_values(array_map(static fn ($n) => '⟦CT:' . $n . '⟧', $matches[1]));
    foreach (array_keys($source->placeholders) as $marker) {
      $count = $found[$marker] ?? 0;
      if ($count === 0) {
        $errors[] = sprintf('Protected value %s (%s) is missing.', $marker, $this->shorten($source->placeholders[$marker]));
      }
      elseif ($count > 1) {
        $errors[] = sprintf('Protected value %s was duplicated.', $marker);
      }
      unset($found[$marker]);
    }
    foreach (array_keys($found) as $unknown) {
      $errors[] = sprintf('Unknown marker %s was introduced.', $unknown);
    }

    if ($source->isHtml) {
      $source_tags = $this->tagCounts($source->text);
      $translated_tags = $this->tagCounts($translated);
      if ($source_tags !== $translated_tags) {
        $errors[] = sprintf('HTML structure changed (source tags: %s; translated tags: %s).', $this->describeTags($source_tags), $this->describeTags($translated_tags));
      }
    }
    elseif ($translated !== strip_tags($translated) && $source->text === strip_tags($source->text)) {
      $errors[] = 'Markup was added to a plain-text value.';
    }

    $source_length = mb_strlen(trim(strip_tags($source->text)));
    $translated_length = mb_strlen(trim(strip_tags($translated)));
    if ($source_length > 40) {
      $ratio = $translated_length / max(1, $source_length);
      if ($ratio < 0.3 || $ratio > 3.5) {
        $warnings[] = sprintf('Translation length differs strongly from the source (ratio %.1f). Check for omissions or additions.', $ratio);
      }
    }

    return ['errors' => $errors, 'warnings' => $warnings];
  }

  /**
   * Counts opening and closing tags by name.
   *
   * @return array<string, int>
   *   Counts keyed like 'p', '/p', 'drupal-media'.
   */
  protected function tagCounts(string $html): array {
    preg_match_all('/<(\/?)\s*([a-zA-Z][a-zA-Z0-9:-]*)/u', $html, $m, PREG_SET_ORDER);
    $counts = [];
    foreach ($m as $match) {
      $key = $match[1] . strtolower($match[2]);
      $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    ksort($counts);
    return $counts;
  }

  /**
   * Describes tag counts for an error message.
   */
  protected function describeTags(array $counts): string {
    $out = [];
    foreach ($counts as $tag => $count) {
      $out[] = $tag . '×' . $count;
    }
    return $out ? implode(', ', $out) : 'none';
  }

  /**
   * Shortens a value for messages.
   */
  protected function shorten(string $value): string {
    return mb_strlen($value) > 60 ? mb_substr($value, 0, 57) . '...' : $value;
  }

}

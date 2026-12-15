<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

use Drupal\content_translate\TranslatableFieldHelper;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Turns entity field values into translation segments and back.
 *
 * A segment is one translatable property of one field item, identified as
 * "field_name|delta|property" (e.g. "body|0|summary"). Everything else on
 * the item (text format, link URI, image target_id, width, height) is
 * copied from the source item untouched when segments are applied, which is
 * how entity references and media stay intact.
 */
class SegmentExtractor {

  /**
   * Constructs the extractor.
   */
  public function __construct(
    protected TranslatableFieldHelper $fieldHelper,
  ) {}

  /**
   * Extracts segments from an entity translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity, already switched to the source language.
   * @param string[] $field_names
   *   Allow-list of fields. Empty means all eligible fields.
   *
   * @return array<string, array{field: string, delta: int, property: string, label: string, text: string, is_html: bool}>
   *   Non-empty segments keyed by segment ID.
   */
  public function extract(ContentEntityInterface $entity, array $field_names = []): array {
    $segments = [];
    $map = $this->fieldHelper->getAgentFieldMap($entity->getEntityTypeId(), $entity->bundle(), $field_names);

    foreach ($map as $field_name => $info) {
      if (!$entity->hasField($field_name)) {
        continue;
      }
      foreach ($entity->get($field_name) as $delta => $item) {
        $values = $item->getValue();
        $plain_format = isset($values['format']) && $values['format'] === 'plain_text';
        foreach ($info['properties'] as $property => $is_html) {
          $text = $values[$property] ?? NULL;
          if (!is_string($text) || trim($text) === '') {
            continue;
          }
          $label = $info['label'];
          if ($property !== 'value') {
            $label .= ' (' . $property . ')';
          }
          $segments[static::segmentId($field_name, (int) $delta, $property)] = [
            'field' => $field_name,
            'delta' => (int) $delta,
            'property' => $property,
            'label' => $label,
            'text' => $text,
            'is_html' => $is_html && !$plain_format,
          ];
        }
      }
    }

    return $segments;
  }

  /**
   * Reads the current values of the given segments from an entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity in the language to read.
   * @param string[] $segment_ids
   *   Segment IDs.
   *
   * @return array<string, string|null>
   *   Current text per segment, NULL when absent.
   */
  public function readValues(ContentEntityInterface $entity, array $segment_ids): array {
    $values = [];
    foreach ($segment_ids as $id) {
      [$field, $delta, $property] = static::parseSegmentId($id);
      $value = NULL;
      if ($entity->hasField($field)) {
        $item = $entity->get($field)->get($delta);
        if ($item) {
          $raw = $item->getValue()[$property] ?? NULL;
          $value = is_string($raw) ? $raw : NULL;
        }
      }
      $values[$id] = $value;
    }
    return $values;
  }

  /**
   * Writes translated segments onto a translation.
   *
   * Each touched field is rebuilt from the source item structure so that
   * non-text properties (format, uri, target_id...) match the source and the
   * number of items matches the source.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The target-language translation object.
   * @param \Drupal\Core\Entity\ContentEntityInterface $source
   *   The source-language translation object.
   * @param array<string, string> $texts
   *   Final text per segment ID.
   */
  public function apply(ContentEntityInterface $translation, ContentEntityInterface $source, array $texts): void {
    $by_field = [];
    foreach ($texts as $id => $text) {
      [$field, $delta, $property] = static::parseSegmentId((string) $id);
      $by_field[$field][$delta][$property] = $text;
    }

    foreach ($by_field as $field => $deltas) {
      if (!$translation->hasField($field) || !$source->hasField($field)) {
        continue;
      }
      $values = $source->get($field)->getValue();
      foreach ($deltas as $delta => $properties) {
        if (!isset($values[$delta])) {
          continue;
        }
        foreach ($properties as $property => $text) {
          $values[$delta][$property] = $text;
        }
      }
      $translation->set($field, $values);
    }
  }

  /**
   * Builds a segment ID.
   */
  public static function segmentId(string $field, int $delta, string $property): string {
    return $field . '|' . $delta . '|' . $property;
  }

  /**
   * Parses a segment ID.
   *
   * @return array{0: string, 1: int, 2: string}
   *   Field name, delta and property.
   */
  public static function parseSegmentId(string $id): array {
    $parts = explode('|', $id, 3);
    return [$parts[0], (int) ($parts[1] ?? 0), $parts[2] ?? 'value'];
  }

}

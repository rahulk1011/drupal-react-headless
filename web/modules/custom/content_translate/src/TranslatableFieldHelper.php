<?php

namespace Drupal\content_translate;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;

/**
 * Determines which fields of an entity should be auto-translated.
 *
 * Text-bearing fields (title, body, plain/formatted text fields) are
 * translated. Fields like images, files, entity references (including
 * taxonomy term references), and other machine/structural fields are
 * always skipped.
 */
class TranslatableFieldHelper {

  /**
   * Field types eligible for automatic text translation.
   *
   * @var string[]
   */
  protected static $translatableFieldTypes = [
    'string',
    'string_long',
    'text',
    'text_long',
    'text_with_summary',
  ];

  /**
   * Field types that carry HTML markup that must be preserved.
   *
   * @var string[]
   */
  protected static $htmlFieldTypes = [
    'text',
    'text_long',
    'text_with_summary',
  ];

  /**
   * Base fields that should never be translated even if type matches.
   *
   * @var string[]
   */
  protected static $excludedFieldNames = [
    'uuid',
    'vid',
    'nid',
    'uid',
    'type',
    'langcode',
    'status',
    'created',
    'changed',
    'promote',
    'sticky',
    'path',
    'menu_link',
    // Block content admin label - not front-end content, skip by default.
    'info',
  ];

  /**
   * Field types handled by the AI agent, and the properties to translate.
   *
   * Value TRUE means the property may contain HTML. Formatted text values
   * whose text format is 'plain_text' are treated as plain text at runtime.
   * Only human-readable properties are listed: link URIs, image/file
   * targets and entity reference target IDs are never sent to a provider.
   *
   * @var array<string, array<string, bool>>
   */
  protected static $agentPropertyMap = [
    'string' => ['value' => FALSE],
    'string_long' => ['value' => FALSE],
    'text' => ['value' => TRUE],
    'text_long' => ['value' => TRUE],
    'text_with_summary' => ['value' => TRUE, 'summary' => TRUE],
    'link' => ['title' => FALSE],
    'image' => ['alt' => FALSE, 'title' => FALSE],
  ];

  /**
   * Extra field names the agent never translates.
   *
   * @var string[]
   */
  protected static $agentExcludedFieldNames = [
    'revision_log',
    'revision_log_message',
    'moderation_state',
    'default_langcode',
    'revision_translation_affected',
  ];

  /**
   * Constructs the helper.
   */
  public function __construct(
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
  ) {}

  /**
   * Gets the list of field names on a bundle that should be translated.
   *
   * @param string $entity_type_id
   *   E.g. 'node' or 'block_content'.
   * @param string $bundle
   *   The bundle/content type machine name.
   *
   * @return array
   *   Array keyed by field name, value TRUE if it carries HTML.
   */
  public function getTranslatableFields($entity_type_id, $bundle) {
    $definitions = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle);
    $fields = [];

    foreach ($definitions as $field_name => $definition) {
      if (in_array($field_name, static::$excludedFieldNames, TRUE)) {
        continue;
      }

      // 'title' on nodes is a base field of type 'string' - always allow it.
      $type = $definition->getType();
      if (!in_array($type, static::$translatableFieldTypes, TRUE)) {
        continue;
      }

      // Skip fields that aren't actually configured as translatable on
      // the entity (site builder may have opted a field out).
      if (method_exists($definition, 'isTranslatable') && $definition->isTranslatable() === FALSE && $field_name !== 'title') {
        continue;
      }

      $fields[$field_name] = in_array($type, static::$htmlFieldTypes, TRUE);
    }

    return $fields;
  }

  /**
   * Returns bundles (content types / block types) for an entity type.
   *
   * @param string $entity_type_id
   *   'node' or 'block_content'.
   *
   * @return array
   *   Bundle machine name => label.
   */
  public function getBundles($entity_type_id) {
    $bundles = $this->bundleInfo->getBundleInfo($entity_type_id);
    $options = [];
    foreach ($bundles as $id => $info) {
      $options[$id] = $info['label'];
    }
    return $options;
  }

  /**
   * Gets fields the AI agent can translate, with their properties.
   *
   * Unlike getTranslatableFields() (used by the classic batch and left
   * unchanged), this also covers link titles and image alt/title texts and
   * reports per-property HTML handling.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle
   *   The bundle.
   * @param string[] $allowed
   *   Optional allow-list of field names. Empty means all eligible fields.
   *
   * @return array<string, array{label: string, type: string, properties: array<string, bool>}>
   *   Eligible fields keyed by field name.
   */
  public function getAgentFieldMap($entity_type_id, $bundle, array $allowed = []) {
    $definitions = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle);
    $fields = [];

    foreach ($definitions as $field_name => $definition) {
      if ($allowed && !in_array($field_name, $allowed, TRUE)) {
        continue;
      }
      if (in_array($field_name, static::$excludedFieldNames, TRUE)
        || in_array($field_name, static::$agentExcludedFieldNames, TRUE)
        || str_starts_with($field_name, 'content_translation_')) {
        continue;
      }
      $type = $definition->getType();
      if (!isset(static::$agentPropertyMap[$type])) {
        continue;
      }
      if ($definition->isComputed() || $definition->isReadOnly()) {
        continue;
      }
      if (!$definition->isTranslatable()) {
        continue;
      }
      $fields[$field_name] = [
        'label' => (string) $definition->getLabel(),
        'type' => $type,
        'properties' => static::$agentPropertyMap[$type],
      ];
    }

    return $fields;
  }

}

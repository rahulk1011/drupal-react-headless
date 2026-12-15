<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Persists AI translation work items (one per entity and target language).
 *
 * An item moves through: queued -> processing -> ready (awaiting review)
 * -> saved (draft written) | discarded. It ends as failed or skipped when
 * nothing can or needs to be saved. The item that was last saved keeps a
 * hash of every source segment, which is what lets the agent avoid
 * retranslating content that has not changed.
 */
class TranslationItemStorage {

  public const TABLE = 'content_translate_agent_item';

  public const STATUS_QUEUED = 'queued';
  public const STATUS_PROCESSING = 'processing';
  public const STATUS_READY = 'ready';
  public const STATUS_SAVED = 'saved';
  public const STATUS_FAILED = 'failed';
  public const STATUS_SKIPPED = 'skipped';
  public const STATUS_DISCARDED = 'discarded';

  /**
   * Statuses that mean work is pending for an entity/language pair.
   */
  public const ACTIVE_STATUSES = [
    self::STATUS_QUEUED,
    self::STATUS_PROCESSING,
    self::STATUS_READY,
  ];

  /**
   * Constructs the storage.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected AccountProxyInterface $currentUser,
  ) {}

  /**
   * Creates an item.
   *
   * @param array $fields
   *   Keys: entity_type, entity_id, source_langcode, target_langcode,
   *   provider, data (array), status (optional), uid (optional).
   *
   * @return int
   *   The new item ID.
   */
  public function create(array $fields): int {
    $now = $this->time->getRequestTime();
    return (int) $this->database->insert(static::TABLE)
      ->fields([
        'entity_type' => $fields['entity_type'],
        'entity_id' => (string) $fields['entity_id'],
        'source_langcode' => $fields['source_langcode'],
        'target_langcode' => $fields['target_langcode'],
        'status' => $fields['status'] ?? static::STATUS_QUEUED,
        'provider' => $fields['provider'] ?? '',
        'source_hash' => $fields['source_hash'] ?? '',
        'data' => json_encode($fields['data'] ?? [], JSON_UNESCAPED_UNICODE),
        'message' => $fields['message'] ?? '',
        'revision_id' => $fields['revision_id'] ?? NULL,
        'uid' => $fields['uid'] ?? (int) $this->currentUser->id(),
        'created' => $now,
        'changed' => $now,
      ])
      ->execute();
  }

  /**
   * Loads one item.
   *
   * @return array|null
   *   The item with 'data' decoded, or NULL.
   */
  public function load(int $id): ?array {
    $row = $this->database->select(static::TABLE, 'i')
      ->fields('i')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return $row ? $this->decode($row) : NULL;
  }

  /**
   * Updates an item.
   *
   * @param int $id
   *   The item ID.
   * @param array $fields
   *   Columns to update. 'data' may be an array.
   */
  public function update(int $id, array $fields): void {
    if (isset($fields['data']) && is_array($fields['data'])) {
      $fields['data'] = json_encode($fields['data'], JSON_UNESCAPED_UNICODE);
    }
    $fields['changed'] = $this->time->getCurrentTime();
    $this->database->update(static::TABLE)
      ->fields($fields)
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Atomically moves an item from one status to another.
   *
   * Used so that a queue worker and a batch never process the same item.
   *
   * @return bool
   *   TRUE if this call performed the transition.
   */
  public function transition(int $id, string $from, string $to): bool {
    $affected = $this->database->update(static::TABLE)
      ->fields(['status' => $to, 'changed' => $this->time->getCurrentTime()])
      ->condition('id', $id)
      ->condition('status', $from)
      ->execute();
    return (bool) $affected;
  }

  /**
   * Finds a pending item for an entity/target pair.
   *
   * @return array|null
   *   The newest active item, or NULL.
   */
  public function loadActive(string $entity_type, string|int $entity_id, string $target_langcode): ?array {
    return $this->loadLatest($entity_type, $entity_id, $target_langcode, static::ACTIVE_STATUSES);
  }

  /**
   * Finds the most recently saved item for an entity/target pair.
   */
  public function loadLatestSaved(string $entity_type, string|int $entity_id, string $target_langcode): ?array {
    return $this->loadLatest($entity_type, $entity_id, $target_langcode, [static::STATUS_SAVED]);
  }

  /**
   * Loads the newest item in one of the given statuses.
   */
  protected function loadLatest(string $entity_type, string|int $entity_id, string $target_langcode, array $statuses): ?array {
    $row = $this->database->select(static::TABLE, 'i')
      ->fields('i')
      ->condition('entity_type', $entity_type)
      ->condition('entity_id', (string) $entity_id)
      ->condition('target_langcode', $target_langcode)
      ->condition('status', $statuses, 'IN')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return $row ? $this->decode($row) : NULL;
  }

  /**
   * Lists items for the review screen.
   *
   * @param array $filters
   *   Optional 'status' and 'target_langcode'.
   * @param int $limit
   *   Items per page.
   *
   * @return array[]
   *   Items, newest first. 'data' is not decoded to keep listings light.
   */
  public function listItems(array $filters = [], int $limit = 50): array {
    $query = $this->database->select(static::TABLE, 'i')
      ->extend(PagerSelectExtender::class)
      ->limit($limit);
    $query->fields('i', [
      'id', 'entity_type', 'entity_id', 'source_langcode', 'target_langcode',
      'status', 'provider', 'message', 'revision_id', 'uid', 'created', 'changed',
    ]);
    if (!empty($filters['status'])) {
      $query->condition('status', $filters['status']);
    }
    if (!empty($filters['target_langcode'])) {
      $query->condition('target_langcode', $filters['target_langcode']);
    }
    $query->orderBy('id', 'DESC');
    return $query->execute()->fetchAllAssoc('id', \PDO::FETCH_ASSOC);
  }

  /**
   * Counts items per status.
   *
   * @return array<string, int>
   *   Counts keyed by status.
   */
  public function countByStatus(): array {
    $query = $this->database->select(static::TABLE, 'i');
    $query->addField('i', 'status');
    $query->addExpression('COUNT(*)', 'total');
    $query->groupBy('status');
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

  /**
   * Deletes items of an entity, optionally for one target language.
   */
  public function deleteForEntity(string $entity_type, string|int $entity_id, ?string $target_langcode = NULL): void {
    $query = $this->database->delete(static::TABLE)
      ->condition('entity_type', $entity_type)
      ->condition('entity_id', (string) $entity_id);
    if ($target_langcode !== NULL) {
      $query->condition('target_langcode', $target_langcode);
    }
    $query->execute();
  }

  /**
   * Decodes a database row.
   */
  protected function decode(array $row): array {
    $row['id'] = (int) $row['id'];
    $row['uid'] = (int) $row['uid'];
    $row['data'] = json_decode((string) ($row['data'] ?? ''), TRUE) ?: [];
    return $row;
  }

}

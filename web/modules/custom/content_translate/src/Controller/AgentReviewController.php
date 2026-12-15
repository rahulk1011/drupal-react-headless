<?php

declare(strict_types=1);

namespace Drupal\content_translate\Controller;

use Drupal\content_translate\Agent\TranslationItemStorage;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists AI translation items for review.
 */
class AgentReviewController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    protected TranslationItemStorage $itemStorage,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('content_translate.agent.item_storage'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Review listing.
   */
  public function listing(Request $request): array {
    $status = (string) $request->query->get('status', '');
    $counts = $this->itemStorage->countByStatus();

    $links = [];
    $links[] = Link::fromTextAndUrl($this->t('All (@n)', ['@n' => array_sum($counts)]), Url::fromRoute('content_translate.agent_review'))->toString();
    foreach ([
      TranslationItemStorage::STATUS_READY => $this->t('Ready for review'),
      TranslationItemStorage::STATUS_QUEUED => $this->t('Queued'),
      TranslationItemStorage::STATUS_FAILED => $this->t('Failed'),
      TranslationItemStorage::STATUS_SAVED => $this->t('Saved as draft'),
      TranslationItemStorage::STATUS_SKIPPED => $this->t('Skipped'),
      TranslationItemStorage::STATUS_DISCARDED => $this->t('Discarded'),
    ] as $key => $label) {
      $links[] = Link::fromTextAndUrl($this->t('@label (@n)', ['@label' => $label, '@n' => $counts[$key] ?? 0]), Url::fromRoute('content_translate.agent_review', [], ['query' => ['status' => $key]]))->toString();
    }

    $node_storage = $this->entityTypeManager()->getStorage('node');
    $rows = [];
    foreach ($this->itemStorage->listItems(['status' => $status]) as $item) {
      $entity = $item['entity_type'] === 'node' ? $node_storage->load($item['entity_id']) : NULL;
      $title = $entity
        ? Link::fromTextAndUrl($entity->label(), $entity->toUrl())->toString()
        : $item['entity_type'] . ':' . $item['entity_id'];

      $operations = [
        'preview' => [
          'title' => in_array($item['status'], [TranslationItemStorage::STATUS_READY, TranslationItemStorage::STATUS_FAILED], TRUE) ? $this->t('Preview') : $this->t('Details'),
          'url' => Url::fromRoute('content_translate.agent_review_item', ['item_id' => $item['id']]),
        ],
      ];

      $rows[] = [
        $item['id'],
        ['data' => ['#markup' => $title]],
        $item['source_langcode'] . ' → ' . $item['target_langcode'],
        $item['status'],
        $item['provider'],
        mb_strimwidth((string) $item['message'], 0, 120, '…'),
        $this->dateFormatter->format((int) $item['changed'], 'short'),
        ['data' => ['#type' => 'operations', '#links' => $operations]],
      ];
    }

    return [
      'filters' => [
        '#markup' => '<p>' . implode(' | ', $links) . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('ID'),
          $this->t('Content'),
          $this->t('Languages'),
          $this->t('Status'),
          $this->t('Provider'),
          $this->t('Message'),
          $this->t('Updated'),
          $this->t('Operations'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No AI translation items yet. Start a run on the Translate tab.'),
      ],
      'pager' => ['#type' => 'pager'],
      '#cache' => ['max-age' => 0],
    ];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\content_translate\Plugin\QueueWorker;

use Drupal\content_translate\Agent\TranslationAgent;
use Drupal\content_translate\RateLimitException;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes AI translation items in the background.
 *
 * Runs on cron (up to 60 seconds per run) or on demand with
 * "drush queue:run content_translate_agent". Results are stored for review;
 * nothing is published.
 *
 * @QueueWorker(
 *   id = "content_translate_agent",
 *   title = @Translation("Content Translate: AI translation agent"),
 *   cron = {"time" = 60}
 * )
 */
class AgentTranslationWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the worker.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected TranslationAgent $agent) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('content_translate.agent'));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    $item_id = (int) ($data['item_id'] ?? 0);
    if (!$item_id) {
      return;
    }
    try {
      $this->agent->processItem($item_id);
    }
    catch (RateLimitException $e) {
      // Leave the item in the queue and stop this cron run; the provider
      // asked us to slow down.
      throw new SuspendQueueException($e->getMessage(), 0, $e);
    }
  }

}

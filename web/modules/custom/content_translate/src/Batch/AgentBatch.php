<?php

declare(strict_types=1);

namespace Drupal\content_translate\Batch;

use Drupal\content_translate\RateLimitException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Batch callbacks for "Translate now" runs of the AI agent.
 *
 * Batch callbacks are static by design in Drupal, so the service container
 * is accessed here; all logic lives in the injected TranslationAgent.
 */
class AgentBatch {

  /**
   * Batch operation: process one agent item.
   */
  public static function process(int $item_id, array &$context): void {
    /** @var \Drupal\content_translate\Agent\TranslationAgent $agent */
    $agent = \Drupal::service('content_translate.agent');
    try {
      $status = $agent->processItem($item_id);
    }
    catch (RateLimitException $e) {
      // Put it in the background queue instead of failing the batch.
      \Drupal::queue($agent::QUEUE)->createItem(['item_id' => $item_id]);
      $status = 'queued';
    }
    $context['results'][$status][] = $item_id;
    $context['message'] = new TranslatableMarkup('Processed translation item @id.', ['@id' => $item_id]);
  }

  /**
   * Batch finished callback.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(new TranslatableMarkup('The AI translation run did not complete.'));
      return;
    }
    $count = static fn (string $status): int => count($results[$status] ?? []);
    $messenger->addStatus(new TranslatableMarkup('AI translation finished: @ready ready for review, @saved saved as drafts, @skipped skipped (already up to date or nothing to translate), @failed failed, @queued moved to the background queue.', [
      '@ready' => $count('ready'),
      '@saved' => $count('saved'),
      '@skipped' => $count('skipped'),
      '@failed' => $count('failed'),
      '@queued' => $count('queued'),
    ]));
    $messenger->addStatus(new TranslatableMarkup('Review the results on the <a href=":url">review page</a>. Nothing has been published.', [
      ':url' => Url::fromRoute('content_translate.agent_review')->toString(),
    ]));
  }

}

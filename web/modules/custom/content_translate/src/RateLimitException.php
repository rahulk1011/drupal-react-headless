<?php

declare(strict_types=1);

namespace Drupal\content_translate;

/**
 * Thrown when a provider rejects a request because of rate or load limits.
 *
 * Extends TranslationApiException so existing callers that catch the parent
 * class keep working unchanged.
 */
class RateLimitException extends TranslationApiException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   The message.
   * @param int $retryAfter
   *   Seconds the provider asked us to wait, 0 when unknown.
   * @param \Throwable|null $previous
   *   The previous exception.
   */
  public function __construct(string $message, protected int $retryAfter = 0, ?\Throwable $previous = NULL) {
    parent::__construct($message, 0, $previous);
  }

  /**
   * Gets the number of seconds to wait before retrying.
   */
  public function getRetryAfter(): int {
    return $this->retryAfter;
  }

}

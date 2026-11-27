<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

/**
 * Thrown when a chunk should be tried again after a delay.
 *
 * Raised when Google keeps answering 429 or a server error past the retry
 * budget, or when another process holds the feed's lock. The chunk has not
 * advanced, so running it again is safe.
 */
final class RetryLaterException extends \RuntimeException {

  /**
   * Constructs the exception.
   *
   * @param int $delay
   *   Seconds to wait before retrying.
   * @param string $message
   *   Why.
   */
  public function __construct(public readonly int $delay, string $message) {
    parent::__construct($message);
  }

}

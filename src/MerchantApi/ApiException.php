<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

/**
 * Thrown when the Merchant API cannot be used at all for a request.
 *
 * Per-product failures inside a batch are reported as results instead.
 * Messages never contain tokens or key material.
 */
class ApiException extends \RuntimeException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   The message.
   * @param int $status
   *   The HTTP status, 0 for transport failures.
   * @param bool $retryable
   *   Whether trying again later may succeed (429, 5xx, timeouts).
   * @param int $retryAfter
   *   Seconds Google asked to wait, 0 when it did not say.
   * @param \Throwable|null $previous
   *   The previous exception.
   */
  public function __construct(
    string $message,
    public readonly int $status = 0,
    public readonly bool $retryable = FALSE,
    public readonly int $retryAfter = 0,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, $status, $previous);
  }

}

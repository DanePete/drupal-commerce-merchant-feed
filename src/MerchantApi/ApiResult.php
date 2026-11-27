<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

/**
 * The outcome of one call inside a Merchant API batch.
 */
final class ApiResult {

  /**
   * Constructs a result.
   *
   * @param int $status
   *   The HTTP status of the nested response; 0 when none arrived.
   * @param array<string, mixed> $body
   *   The decoded JSON body.
   * @param string $error
   *   Google's error message, shortened; empty on success.
   * @param int $retryAfter
   *   Seconds Google asked to wait before retrying, 0 if it did not say.
   */
  public function __construct(
    public readonly int $status,
    public readonly array $body = [],
    public readonly string $error = '',
    public readonly int $retryAfter = 0,
  ) {}

  /**
   * Whether the call succeeded.
   */
  public function isSuccess(): bool {
    return $this->status >= 200 && $this->status < 300;
  }

  /**
   * Whether trying again later may succeed.
   */
  public function isRetryable(): bool {
    return !$this->isSuccess() && RetryPolicy::isRetryable($this->status);
  }

}

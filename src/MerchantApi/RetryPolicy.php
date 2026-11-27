<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

/**
 * Exponential backoff with jitter, as Google asks of Merchant API clients.
 *
 * @see https://developers.google.com/merchant/api/guides/quotas-limits/quotas
 */
class RetryPolicy {

  /**
   * HTTP statuses worth retrying: quota exhaustion and server errors.
   */
  public const RETRYABLE_STATUSES = [408, 429, 500, 502, 503, 504];

  /**
   * Constructs the policy.
   *
   * @param int $maxAttempts
   *   Attempts per request, including the first.
   * @param float $baseDelay
   *   Seconds before the first retry.
   * @param float $maxDelay
   *   The longest single wait, in seconds.
   * @param float $maxTotalWait
   *   The most a request may wait in total before giving up for this run; the
   *   queue then retries the chunk later instead of holding a cron worker.
   * @param \Closure|null $random
   *   Returns a float in [0, 1); injectable so tests are deterministic.
   */
  public function __construct(
    public readonly int $maxAttempts = 5,
    public readonly float $baseDelay = 1.0,
    public readonly float $maxDelay = 32.0,
    public readonly float $maxTotalWait = 60.0,
    protected ?\Closure $random = NULL,
  ) {}

  /**
   * Whether a status is worth retrying.
   */
  public static function isRetryable(int $status): bool {
    return $status === 0 || in_array($status, self::RETRYABLE_STATUSES, TRUE);
  }

  /**
   * Returns the wait before retry number $attempt (1 for the first retry).
   *
   * Half the exponential delay plus a random half ("equal jitter"), so
   * clients that failed together do not retry together. A Retry-After from
   * Google wins when it is longer.
   *
   * @param int $attempt
   *   The retry number, from 1.
   * @param int $retry_after
   *   Seconds Google asked to wait, 0 if none.
   */
  public function delay(int $attempt, int $retry_after = 0): float {
    $exponential = min($this->maxDelay, $this->baseDelay * (2 ** max(0, $attempt - 1)));
    $random = $this->random ? ($this->random)() : mt_rand() / (mt_getrandmax() + 1);
    $delay = $exponential / 2 + $exponential / 2 * $random;
    return min($this->maxDelay, max($delay, (float) $retry_after));
  }

  /**
   * Whether Google asked for a wait this request should not sit through.
   *
   * A Retry-After longer than one backoff step, or than what is left of the
   * wait budget, is not shortened: the run hands back to the queue with the
   * delay Google asked for.
   */
  public function hintExceedsBudget(int $retry_after, float $waited): bool {
    return $retry_after > 0 && ($retry_after > $this->maxDelay || $waited + $retry_after > $this->maxTotalWait);
  }

  /**
   * Whether an error body reports an exhausted daily quota.
   *
   * Google names the quota in the error message or in its ErrorInfo and
   * QuotaFailure details; daily limits say "per day" or "daily".
   *
   * @param array<string, mixed> $body
   *   The decoded error response.
   */
  public static function isDailyQuota(array $body): bool {
    $error = (array) ($body['error'] ?? []);
    $texts = [(string) ($error['message'] ?? '')];
    foreach ((array) ($error['details'] ?? []) as $detail) {
      if (!is_array($detail)) {
        continue;
      }
      $texts[] = (string) ($detail['reason'] ?? '');
      foreach ((array) ($detail['metadata'] ?? []) as $value) {
        $texts[] = is_scalar($value) ? (string) $value : '';
      }
      foreach ((array) ($detail['violations'] ?? []) as $violation) {
        $texts[] = is_array($violation) ? (string) ($violation['description'] ?? '') . ' ' . (string) ($violation['subject'] ?? '') : '';
      }
    }
    return (bool) preg_match('/per[ _-]?day|daily/i', implode(' ', $texts));
  }

  /**
   * Seconds until Merchant API daily quotas reset, at 12:00 UTC.
   */
  public static function secondsUntilDailyReset(int $now): int {
    $reset = gmmktime(12, 0, 0, (int) gmdate('n', $now), (int) gmdate('j', $now), (int) gmdate('Y', $now));
    if ($reset <= $now) {
      $reset += 86400;
    }
    return $reset - $now;
  }

  /**
   * Parses a Retry-After header (seconds or an HTTP date) into seconds.
   */
  public static function parseRetryAfter(string $header, int $now): int {
    $header = trim($header);
    if ($header === '') {
      return 0;
    }
    if (ctype_digit($header)) {
      return (int) $header;
    }
    $time = strtotime($header);
    return $time !== FALSE ? max(0, $time - $now) : 0;
  }

  /**
   * Reads google.rpc.RetryInfo ("retryDelay": "30s") from an error body.
   *
   * @param array<string, mixed> $body
   *   The decoded error response.
   */
  public static function retryInfoSeconds(array $body): int {
    foreach ((array) ($body['error']['details'] ?? []) as $detail) {
      if (is_array($detail) && str_ends_with((string) ($detail['@type'] ?? ''), 'google.rpc.RetryInfo') && preg_match('/^(\d+(?:\.\d+)?)s$/', (string) ($detail['retryDelay'] ?? ''), $m)) {
        return (int) ceil((float) $m[1]);
      }
    }
    return 0;
  }

}

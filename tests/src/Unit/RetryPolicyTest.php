<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\MerchantApi\RetryPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests exponential backoff with jitter.
 */
#[CoversClass(RetryPolicy::class)]
#[Group('commerce_merchant_feed')]
final class RetryPolicyTest extends UnitTestCase {

  /**
   * Delays double, stay within half and all of the step, and are capped.
   */
  public function testDelays(): void {
    $low = new RetryPolicy(random: static fn (): float => 0.0);
    $high = new RetryPolicy(random: static fn (): float => 0.999999);
    $this->assertEqualsWithDelta(0.5, $low->delay(1), 0.0001);
    $this->assertEqualsWithDelta(1.0, $high->delay(1), 0.0001);
    $this->assertEqualsWithDelta(2.0, $low->delay(3), 0.0001);
    $this->assertEqualsWithDelta(4.0, $high->delay(3), 0.0001);
    $this->assertEqualsWithDelta(16.0, $low->delay(20), 0.0001, 'Capped at the maximum.');
    $this->assertEqualsWithDelta(32.0, $high->delay(20), 0.0001);
  }

  /**
   * A longer Retry-After wins, within the cap.
   */
  public function testRetryAfter(): void {
    $policy = new RetryPolicy(random: static fn (): float => 0.0);
    $this->assertEqualsWithDelta(10.0, $policy->delay(1, 10), 0.0001);
    $this->assertEqualsWithDelta(32.0, $policy->delay(1, 3600), 0.0001);
    $this->assertSame(120, RetryPolicy::parseRetryAfter('120', 0));
    $this->assertSame(30, RetryPolicy::parseRetryAfter('Wed, 25 Nov 2026 00:00:30 GMT', 1795564800));
    $this->assertSame(0, RetryPolicy::parseRetryAfter('', 0));
    $this->assertSame(0, RetryPolicy::parseRetryAfter('soon', 0));
    $this->assertSame(31, RetryPolicy::retryInfoSeconds([
      'error' => ['details' => [['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '30.2s']]],
    ]));
    $this->assertSame(0, RetryPolicy::retryInfoSeconds(['error' => ['details' => [['@type' => 'other']]]]));
  }

  /**
   * Long hints hand back to the queue; daily quotas wait for the reset.
   */
  public function testHintsAndDailyQuotas(): void {
    $policy = new RetryPolicy();
    $this->assertFalse($policy->hintExceedsBudget(0, 0.0));
    $this->assertFalse($policy->hintExceedsBudget(10, 0.0));
    $this->assertTrue($policy->hintExceedsBudget(33, 0.0), 'Longer than one backoff step.');
    $this->assertTrue($policy->hintExceedsBudget(20, 45.0), 'Longer than the budget left.');

    $this->assertTrue(RetryPolicy::isDailyQuota(['error' => ['message' => 'Quota exceeded: requests per day']]));
    $info = [
      '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
      'reason' => 'RATE_LIMIT_EXCEEDED',
      'metadata' => ['quota_limit' => 'ProductInputsPerDayPerAccount'],
    ];
    $this->assertTrue(RetryPolicy::isDailyQuota(['error' => ['details' => [$info]]]));
    $this->assertFalse(RetryPolicy::isDailyQuota(['error' => ['message' => 'Quota exceeded: requests per minute']]));

    // 2026-11-25 00:00 UTC: twelve hours to the reset; at 13:00, 23.
    $this->assertSame(12 * 3600, RetryPolicy::secondsUntilDailyReset(1795564800));
    $this->assertSame(23 * 3600, RetryPolicy::secondsUntilDailyReset(1795564800 + 13 * 3600));
  }

  /**
   * Only throttling, timeouts and server errors are retried.
   */
  public function testRetryableStatuses(): void {
    foreach ([0, 408, 429, 500, 502, 503, 504] as $status) {
      $this->assertTrue(RetryPolicy::isRetryable($status), (string) $status);
    }
    foreach ([200, 400, 401, 403, 404, 409, 501] as $status) {
      $this->assertFalse(RetryPolicy::isRetryable($status), (string) $status);
    }
  }

}

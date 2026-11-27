<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

/**
 * Waits between retries.
 *
 * A service of its own so tests replace it and never actually sleep.
 */
class Pause {

  /**
   * Waits the given number of seconds.
   */
  public function wait(float $seconds): void {
    if ($seconds > 0) {
      usleep((int) round($seconds * 1000000));
    }
  }

}

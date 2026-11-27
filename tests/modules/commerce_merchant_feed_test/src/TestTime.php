<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test;

use Drupal\Component\Datetime\Time;

/**
 * The system clock, moved forward by a test.
 *
 * Kernel tests set the offset to see what a run does weeks later. It is a
 * static property, not state, because state itself depends on the clock.
 */
final class TestTime extends Time {

  /**
   * Seconds added to every reading.
   */
  public static int $offset = 0;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return parent::getRequestTime() + self::$offset;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return parent::getRequestMicroTime() + self::$offset;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return parent::getCurrentTime() + self::$offset;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return parent::getCurrentMicroTime() + self::$offset;
  }

}

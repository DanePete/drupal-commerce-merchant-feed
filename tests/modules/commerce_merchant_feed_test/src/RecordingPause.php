<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test;

use Drupal\commerce_merchant_feed\MerchantApi\Pause;
use Drupal\Core\State\StateInterface;

/**
 * Records the waits the client asks for instead of sleeping.
 */
final class RecordingPause extends Pause {

  /**
   * The state key holding the recorded waits.
   */
  public const STATE = 'commerce_merchant_feed_test.pauses';

  /**
   * Constructs the pause.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(protected StateInterface $state) {}

  /**
   * {@inheritdoc}
   */
  public function wait(float $seconds): void {
    $pauses = $this->state->get(self::STATE, []);
    $pauses[] = $seconds;
    $this->state->set(self::STATE, $pauses);
  }

}

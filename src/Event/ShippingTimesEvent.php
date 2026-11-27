<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Event;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\EventDispatcher\Event;

/**
 * Lets a module supply handling and transit business days for a variation.
 *
 * The times start as the feed's configured defaults (each NULL when unset).
 * A delivery promise module sets them per variation: handling is the business
 * days from order to dispatch (0 = ships the same day), transit the business
 * days from dispatch to delivery. Values are whole business days, as Google
 * counts them against the business days set in Merchant Center.
 *
 * Handling times are published as min_handling_time and max_handling_time.
 * Transit times can only be published inside a "shipping" override, which
 * needs a price, so they are written only when the feed has a shipping
 * override configured.
 *
 * Subscribe to MerchantFeedEvents::SHIPPING_TIMES, or to the string
 * 'commerce_merchant_feed.shipping_times' to avoid depending on this module.
 */
final class ShippingTimesEvent extends Event {

  /**
   * Constructs the event.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed being built.
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation, in the feed's content language.
   * @param string $availability
   *   The availability already decided (in_stock, backorder...), so a promise
   *   can add a backorder lead time.
   * @param int|null $minHandlingTime
   *   Minimum handling business days.
   * @param int|null $maxHandlingTime
   *   Maximum handling business days.
   * @param int|null $minTransitTime
   *   Minimum transit business days.
   * @param int|null $maxTransitTime
   *   Maximum transit business days.
   */
  public function __construct(
    public readonly MerchantFeedInterface $feed,
    public readonly ProductVariationInterface $variation,
    public readonly string $availability,
    protected ?int $minHandlingTime = NULL,
    protected ?int $maxHandlingTime = NULL,
    protected ?int $minTransitTime = NULL,
    protected ?int $maxTransitTime = NULL,
  ) {}

  /**
   * Sets the handling time range in business days.
   *
   * @throws \InvalidArgumentException
   *   When a bound is negative or the minimum exceeds the maximum.
   */
  public function setHandlingTime(?int $min, ?int $max): self {
    $this->assertRange($min, $max);
    $this->minHandlingTime = $min;
    $this->maxHandlingTime = $max;
    return $this;
  }

  /**
   * Sets the transit time range in business days.
   *
   * @throws \InvalidArgumentException
   *   When a bound is negative or the minimum exceeds the maximum.
   */
  public function setTransitTime(?int $min, ?int $max): self {
    $this->assertRange($min, $max);
    $this->minTransitTime = $min;
    $this->maxTransitTime = $max;
    return $this;
  }

  /**
   * Returns the minimum handling time.
   */
  public function getMinHandlingTime(): ?int {
    return $this->minHandlingTime;
  }

  /**
   * Returns the maximum handling time.
   */
  public function getMaxHandlingTime(): ?int {
    return $this->maxHandlingTime;
  }

  /**
   * Returns the minimum transit time.
   */
  public function getMinTransitTime(): ?int {
    return $this->minTransitTime;
  }

  /**
   * Returns the maximum transit time.
   */
  public function getMaxTransitTime(): ?int {
    return $this->maxTransitTime;
  }

  /**
   * Validates a business-day range.
   */
  private function assertRange(?int $min, ?int $max): void {
    if (($min !== NULL && $min < 0) || ($max !== NULL && $max < 0)) {
      throw new \InvalidArgumentException('Business days cannot be negative.');
    }
    if ($min !== NULL && $max !== NULL && $min > $max) {
      throw new \InvalidArgumentException('The minimum cannot exceed the maximum.');
    }
  }

}

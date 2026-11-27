<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Event;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Lets a module alter or exclude one item before validation.
 *
 * Any attribute can be changed through $event->item except the prices, which
 * come only from the guarded anonymous price resolution. To change what a feed
 * charges, write a Commerce price resolver: it receives a Context whose data
 * carries the feed ID under 'commerce_merchant_feed'.
 */
final class FeedItemEvent extends Event {

  /**
   * Why the item was excluded, or NULL.
   */
  protected ?TranslatableMarkup $exclusionReason = NULL;

  /**
   * Constructs the event.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed being built.
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation, in the feed's content language.
   * @param \Drupal\commerce_merchant_feed\Feed\FeedItem $item
   *   The item built from configuration.
   */
  public function __construct(
    public readonly MerchantFeedInterface $feed,
    public readonly ProductVariationInterface $variation,
    public readonly FeedItem $item,
  ) {}

  /**
   * Leaves the item out of the feed, with a reason for the report.
   */
  public function exclude(TranslatableMarkup $reason): void {
    $this->exclusionReason = $reason;
    $this->stopPropagation();
  }

  /**
   * Whether a subscriber excluded the item.
   */
  public function isExcluded(): bool {
    return $this->exclusionReason !== NULL;
  }

  /**
   * Returns the exclusion reason.
   */
  public function getExclusionReason(): ?TranslatableMarkup {
    return $this->exclusionReason;
  }

}

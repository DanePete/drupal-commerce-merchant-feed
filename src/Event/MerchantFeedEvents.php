<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Event;

/**
 * Event names dispatched by Commerce Merchant Feed.
 *
 * Integrating modules that must not depend on this one can subscribe with the
 * string values directly, so nothing of this module is loaded when it is
 * absent.
 */
final class MerchantFeedEvents {

  /**
   * Fills handling and transit times for one variation.
   *
   * @Event
   *
   * @see \Drupal\commerce_merchant_feed\Event\ShippingTimesEvent
   */
  public const SHIPPING_TIMES = 'commerce_merchant_feed.shipping_times';

  /**
   * Alters or excludes one built item before it is validated and written.
   *
   * @Event
   *
   * @see \Drupal\commerce_merchant_feed\Event\FeedItemEvent
   */
  public const ITEM_ALTER = 'commerce_merchant_feed.item_alter';

}

<?php

/**
 * @file
 * Hooks and events provided by Commerce Merchant Feed.
 *
 * The module has no alter hooks of its own beyond plugin info alters; modules
 * integrate through events, plugins and Commerce price resolvers.
 *
 * Events (see \Drupal\commerce_merchant_feed\Event\MerchantFeedEvents):
 * - 'commerce_merchant_feed.shipping_times': fill handling and transit
 *   business days per variation. A delivery promise module subscribes to it.
 *   See \Drupal\commerce_merchant_feed\Event\ShippingTimesEvent.
 * - 'commerce_merchant_feed.item_alter': change any attribute of a built
 *   item, add attributes the module does not know (they are written to the
 *   XML feed and sent as Merchant API custom attributes), or exclude the item
 *   with a reason shown in the report. Prices cannot be changed here.
 *   See \Drupal\commerce_merchant_feed\Event\FeedItemEvent.
 *
 * A module that must not depend on this one can subscribe with the string
 * event names, so none of this module's classes are referenced while it is
 * not installed:
 *
 * @code
 * final class PromiseSubscriber implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return ['commerce_merchant_feed.shipping_times' => 'onShippingTimes'];
 *   }
 *
 *   public function onShippingTimes(object $event): void {
 *     // $event->variation, $event->feed and $event->availability are public.
 *     $event->setHandlingTime(0, 1);
 *     $event->setTransitTime(2, 4);
 *   }
 *
 * }
 * @endcode
 *
 * To change what a feed charges, write a Commerce price resolver (tagged
 * commerce_price.price_resolver). It receives a Context whose data holds the
 * feed ID under 'commerce_merchant_feed', and an anonymous customer. A
 * resolver that reads the current user instead of the Context is reported by
 * the price probe; the feed still publishes the price resolved for an
 * anonymous customer.
 *
 * Plugins:
 * - Feed formats: classes in Plugin/MerchantFeedFormat with the
 *   #[MerchantFeedFormat] attribute, implementing
 *   \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatInterface.
 * - Availability sources: classes in Plugin/AvailabilitySource with the
 *   #[AvailabilitySource] attribute, implementing
 *   \Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters merchant feed format plugin definitions.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   Definitions keyed by plugin ID: label, description, filename, mimeType.
 */
function hook_commerce_merchant_feed_format_info_alter(array &$definitions): void {
  // Serve the Google XML feed under the name an old integration expects.
  if (isset($definitions['google_xml'])) {
    $definitions['google_xml']['filename'] = 'products.xml';
  }
}

/**
 * Alters availability source plugin definitions.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   Definitions keyed by plugin ID: label, description, requires.
 */
function hook_commerce_merchant_feed_availability_source_info_alter(array &$definitions): void {
  unset($definitions['always_in_stock']);
}

/**
 * @} End of "addtogroup hooks".
 */

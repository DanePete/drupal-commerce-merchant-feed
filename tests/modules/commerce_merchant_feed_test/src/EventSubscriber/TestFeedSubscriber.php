<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test\EventSubscriber;

use Drupal\commerce_merchant_feed\Event\FeedItemEvent;
use Drupal\commerce_merchant_feed\Event\ShippingTimesEvent;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Plays an integrating module, such as a delivery promise module.
 *
 * Subscribes by the event names' string values, the way a module that must
 * not depend on Commerce Merchant Feed would.
 */
final class TestFeedSubscriber implements EventSubscriberInterface {

  /**
   * State key: [min handling, max handling, min transit, max transit].
   */
  public const SHIPPING = 'commerce_merchant_feed_test.shipping';

  /**
   * State key: SKUs to exclude.
   */
  public const EXCLUDE = 'commerce_merchant_feed_test.exclude';

  /**
   * State key: attribute values to set on every item.
   */
  public const ALTER = 'commerce_merchant_feed_test.alter';

  /**
   * State key: when TRUE, try to change the price (which must fail).
   */
  public const SET_PRICE = 'commerce_merchant_feed_test.set_price';

  /**
   * State key: an exclusion reason, as a subscriber might build it.
   */
  public const EXCLUDE_REASON = 'commerce_merchant_feed_test.exclude_reason';

  /**
   * State key: a SKU whose item alteration throws a TypeError.
   */
  public const ERROR_SKU = 'commerce_merchant_feed_test.error_sku';

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(protected StateInterface $state) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'commerce_merchant_feed.shipping_times' => 'onShippingTimes',
      'commerce_merchant_feed.item_alter' => 'onItemAlter',
    ];
  }

  /**
   * Supplies shipping times, adding two days to backorders.
   */
  public function onShippingTimes(ShippingTimesEvent $event): void {
    $times = $this->state->get(self::SHIPPING);
    if (!is_array($times)) {
      return;
    }
    $extra = $event->availability === 'backorder' ? 2 : 0;
    $event->setHandlingTime($times[0] + $extra, $times[1] + $extra);
    $event->setTransitTime($times[2], $times[3]);
  }

  /**
   * Alters or excludes items.
   */
  public function onItemAlter(FeedItemEvent $event): void {
    if ($this->state->get(self::ERROR_SKU) === $event->item->sku) {
      throw new \TypeError('A subscriber called a method on null.');
    }
    if (in_array($event->item->sku, (array) $this->state->get(self::EXCLUDE, []), TRUE)) {
      $reason = (string) $this->state->get(self::EXCLUDE_REASON, '');
      // A careless subscriber that builds its reason from product data.
      // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
      $event->exclude($reason !== '' ? new TranslatableMarkup($reason) : new TranslatableMarkup('Excluded by the test subscriber.'));
      return;
    }
    foreach ((array) $this->state->get(self::ALTER, []) as $name => $value) {
      $event->item->set($name, $value);
    }
    if ($this->state->get(self::SET_PRICE)) {
      $event->item->set('price', '0.01 USD');
    }
  }

}

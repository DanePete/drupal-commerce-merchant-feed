<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Hook;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Run\ChangeTracker;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Marks variations for an early push when they or their product are saved.
 *
 * The hooks only write a mark and, at most once per feed, a queue item, so a
 * save never waits for Google.
 */
final class ChangeSyncHooks {

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\commerce_merchant_feed\Run\ChangeTracker $tracker
   *   The change tracker.
   */
  public function __construct(protected ChangeTracker $tracker) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() for commerce_product_variation.
   */
  #[Hook('commerce_product_variation_insert')]
  #[Hook('commerce_product_variation_update')]
  #[Hook('commerce_product_variation_delete')]
  public function variationChanged(ProductVariationInterface $variation): void {
    $this->tracker->markChanged([(int) $variation->id()]);
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for commerce_product.
   *
   * A product's title, body, status or stores feed every variation.
   */
  #[Hook('commerce_product_insert')]
  #[Hook('commerce_product_update')]
  #[Hook('commerce_product_delete')]
  public function productChanged(ProductInterface $product): void {
    $this->tracker->markChanged(array_map('intval', $product->getVariationIds()));
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for commerce_merchant_feed.
   */
  #[Hook('commerce_merchant_feed_insert')]
  #[Hook('commerce_merchant_feed_update')]
  public function feedSaved(MerchantFeedInterface $feed): void {
    $this->tracker->resetFeeds();
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for commerce_merchant_feed.
   */
  #[Hook('commerce_merchant_feed_delete')]
  public function feedDeleted(MerchantFeedInterface $feed): void {
    $this->tracker->resetFeeds();
    $this->tracker->deleteFeed((string) $feed->id());
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->tracker->requeueStranded();
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\EventSubscriber;

use Drupal\commerce_merchant_feed\Run\ChangeTracker;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Pushes a stock change soon, as a save would be.
 *
 * Commerce Stock records stock movements without saving the variation, so
 * the save hooks never see a sell-out or a restock, and Google keeps showing
 * the old availability until the next scheduled push. Its local storage
 * announces each transaction; the event is subscribed to by name, so this
 * module does not depend on Commerce Stock. Other stock systems can call
 * ChangeTracker::markChanged() the same way.
 */
final class StockChangeSubscriber implements EventSubscriberInterface {

  /**
   * Commerce Stock local storage's "transaction inserted" event.
   */
  public const STOCK_TRANSACTION_INSERT = 'commerce_stock_local.stock_transaction.insert';

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\commerce_merchant_feed\Run\ChangeTracker $changeTracker
   *   The change tracker.
   */
  public function __construct(protected ChangeTracker $changeTracker) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [self::STOCK_TRANSACTION_INSERT => 'onStockTransaction'];
  }

  /**
   * Marks the variation whose stock moved.
   */
  public function onStockTransaction(object $event): void {
    if (!method_exists($event, 'getEntity')) {
      return;
    }
    $entity = $event->getEntity();
    if ($entity instanceof ProductVariationInterface && !$entity->isNew()) {
      $this->changeTracker->markChanged([(int) $entity->id()]);
    }
  }

}

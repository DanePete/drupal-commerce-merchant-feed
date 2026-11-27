<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\AvailabilitySource;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Attribute\AvailabilitySource;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceBase;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Reports every syndicated variation as in stock.
 */
#[AvailabilitySource(
  id: 'always_in_stock',
  label: new TranslatableMarkup('Always in stock'),
  description: new TranslatableMarkup('For stores that do not track stock. Unpublished variations are never syndicated.'),
)]
final class AlwaysInStock extends AvailabilitySourceBase {

  /**
   * {@inheritdoc}
   */
  public function getAvailability(ProductVariationInterface $variation, Context $context): string {
    return 'in_stock';
  }

}

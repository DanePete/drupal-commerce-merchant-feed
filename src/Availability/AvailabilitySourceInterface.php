<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Availability;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Feed\AttributeRegistry;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\DependentPluginInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Plugin\PluginFormInterface;

/**
 * Decides the availability Google is told for a variation.
 */
interface AvailabilitySourceInterface extends PluginInspectionInterface, ConfigurableInterface, DependentPluginInterface, PluginFormInterface {

  /**
   * The availability values Google accepts.
   */
  public const VALUES = AttributeRegistry::AVAILABILITY;

  /**
   * Returns the administrative label.
   */
  public function label(): string;

  /**
   * Returns the availability of a variation.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   * @param \Drupal\commerce\Context $context
   *   The anonymous customer and feed store context.
   *
   * @return string
   *   One of static::VALUES.
   */
  public function getAvailability(ProductVariationInterface $variation, Context $context): string;

}

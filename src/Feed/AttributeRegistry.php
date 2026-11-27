<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The product attributes this module can syndicate, in feed column order.
 *
 * The order is part of the TSV contract: columns are written in this order,
 * so it must not depend on anything but configuration.
 */
final class AttributeRegistry {

  /**
   * The source ID for a fixed value typed into the feed form.
   */
  public const SOURCE_STATIC = 'static';

  /**
   * Availability keywords Google accepts.
   */
  public const AVAILABILITY = ['in_stock', 'out_of_stock', 'preorder', 'backorder'];

  /**
   * Condition keywords Google accepts.
   */
  public const CONDITIONS = ['new', 'refurbished', 'used'];

  /**
   * Age group keywords Google accepts.
   */
  public const AGE_GROUPS = ['newborn', 'infant', 'toddler', 'kids', 'adult'];

  /**
   * Gender keywords Google accepts.
   */
  public const GENDERS = ['male', 'female', 'unisex'];

  /**
   * Built definitions, keyed by attribute name.
   *
   * @var array<string, \Drupal\commerce_merchant_feed\Feed\AttributeDefinition>|null
   */
  private static ?array $definitions = NULL;

  /**
   * Returns every attribute definition, keyed by attribute name.
   *
   * @return array<string, \Drupal\commerce_merchant_feed\Feed\AttributeDefinition>
   *   The definitions in column order.
   */
  public static function all(): array {
    if (self::$definitions !== NULL) {
      return self::$definitions;
    }
    $list = [
      new AttributeDefinition('id', new TranslatableMarkup('ID'), AttributeKind::Computed, maxLength: 50, required: TRUE, computedSources: [
        'computed:sku' => new TranslatableMarkup('Variation SKU'),
        'computed:variation_id' => new TranslatableMarkup('Variation ID'),
      ], defaultSource: 'computed:sku', truncate: FALSE),
      new AttributeDefinition('title', new TranslatableMarkup('Title'), AttributeKind::Text, maxLength: 150, required: TRUE, defaultSource: 'variation:title'),
      new AttributeDefinition('description', new TranslatableMarkup('Description'), AttributeKind::Text, maxLength: 5000, required: TRUE, defaultSource: 'product:body'),
      new AttributeDefinition('link', new TranslatableMarkup('Link'), AttributeKind::Computed, maxLength: 2000, required: TRUE, mappable: FALSE),
      new AttributeDefinition('image_link', new TranslatableMarkup('Image link'), AttributeKind::Image, maxLength: 2000, required: TRUE, truncate: FALSE),
      new AttributeDefinition('additional_image_link', new TranslatableMarkup('Additional image links'), AttributeKind::Images, maxLength: 2000, maxValues: 10, truncate: FALSE),
      new AttributeDefinition('availability', new TranslatableMarkup('Availability'), AttributeKind::Computed, required: TRUE, allowedValues: self::AVAILABILITY, mappable: FALSE),
      new AttributeDefinition('availability_date', new TranslatableMarkup('Availability date'), AttributeKind::Date),
      new AttributeDefinition('price', new TranslatableMarkup('Price'), AttributeKind::Computed, required: TRUE, mappable: FALSE),
      new AttributeDefinition('sale_price', new TranslatableMarkup('Sale price'), AttributeKind::Computed, mappable: FALSE),
      new AttributeDefinition('brand', new TranslatableMarkup('Brand'), AttributeKind::Text, maxLength: 70, computedSources: [
        'computed:store_name' => new TranslatableMarkup('Store name (for products you make yourself)'),
      ]),
      new AttributeDefinition('gtin', new TranslatableMarkup('GTIN'), AttributeKind::Gtin, maxLength: 14, truncate: FALSE),
      new AttributeDefinition('mpn', new TranslatableMarkup('MPN'), AttributeKind::Text, maxLength: 70, truncate: FALSE),
      new AttributeDefinition('identifier_exists', new TranslatableMarkup('Identifier exists'), AttributeKind::Boolean, computedSources: [
        'computed:auto' => new TranslatableMarkup('Automatic: "no" when the item has neither GTIN nor MPN'),
      ]),
      new AttributeDefinition('condition', new TranslatableMarkup('Condition'), AttributeKind::Enum, allowedValues: self::CONDITIONS),
      new AttributeDefinition('adult', new TranslatableMarkup('Adult'), AttributeKind::Boolean),
      new AttributeDefinition('age_group', new TranslatableMarkup('Age group'), AttributeKind::Enum, allowedValues: self::AGE_GROUPS),
      new AttributeDefinition('gender', new TranslatableMarkup('Gender'), AttributeKind::Enum, allowedValues: self::GENDERS),
      new AttributeDefinition('color', new TranslatableMarkup('Color'), AttributeKind::Text, maxLength: 100),
      new AttributeDefinition('size', new TranslatableMarkup('Size'), AttributeKind::Text, maxLength: 100),
      new AttributeDefinition('material', new TranslatableMarkup('Material'), AttributeKind::Text, maxLength: 200),
      new AttributeDefinition('pattern', new TranslatableMarkup('Pattern'), AttributeKind::Text, maxLength: 100),
      new AttributeDefinition('item_group_id', new TranslatableMarkup('Item group ID'), AttributeKind::Text, maxLength: 50, computedSources: [
        'computed:product' => new TranslatableMarkup('Product ID, when the product has more than one variation'),
      ], defaultSource: 'computed:product', truncate: FALSE),
      new AttributeDefinition('google_product_category', new TranslatableMarkup('Google product category'), AttributeKind::Text, maxLength: 750, hierarchical: TRUE),
      new AttributeDefinition('product_type', new TranslatableMarkup('Product type'), AttributeKind::Text, maxLength: 750, computedSources: [
        'computed:product_bundle' => new TranslatableMarkup('Product type label'),
      ], hierarchical: TRUE),
      new AttributeDefinition('shipping_weight', new TranslatableMarkup('Shipping weight'), AttributeKind::Weight, defaultSource: 'variation:weight'),
      new AttributeDefinition('product_weight', new TranslatableMarkup('Product weight'), AttributeKind::Weight),
      new AttributeDefinition('shipping_label', new TranslatableMarkup('Shipping label'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      new AttributeDefinition('transit_time_label', new TranslatableMarkup('Transit time label'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      new AttributeDefinition('min_handling_time', new TranslatableMarkup('Minimum handling time'), AttributeKind::Computed, mappable: FALSE),
      new AttributeDefinition('max_handling_time', new TranslatableMarkup('Maximum handling time'), AttributeKind::Computed, mappable: FALSE),
      new AttributeDefinition('shipping', new TranslatableMarkup('Shipping'), AttributeKind::Computed, mappable: FALSE),
      new AttributeDefinition('custom_label_0', new TranslatableMarkup('Custom label 0'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      new AttributeDefinition('custom_label_1', new TranslatableMarkup('Custom label 1'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      new AttributeDefinition('custom_label_2', new TranslatableMarkup('Custom label 2'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      new AttributeDefinition('custom_label_3', new TranslatableMarkup('Custom label 3'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      new AttributeDefinition('custom_label_4', new TranslatableMarkup('Custom label 4'), AttributeKind::Text, maxLength: 100, truncate: FALSE),
      // Google's agentic checkout flag, documented in its Universal Commerce
      // Protocol guide, not yet in the product data specification. Only for
      // merchants admitted to that program (US, Canada, Australia).
      new AttributeDefinition('native_commerce', new TranslatableMarkup('Native commerce: checkout eligibility (Google checkout program members only)'), AttributeKind::Boolean),
    ];
    $definitions = [];
    foreach ($list as $definition) {
      $definitions[$definition->name] = $definition;
    }
    return self::$definitions = $definitions;
  }

  /**
   * Returns one definition.
   *
   * @param string $name
   *   The attribute name.
   *
   * @return \Drupal\commerce_merchant_feed\Feed\AttributeDefinition
   *   The definition.
   *
   * @throws \InvalidArgumentException
   *   When the attribute is unknown.
   */
  public static function get(string $name): AttributeDefinition {
    $all = self::all();
    if (!isset($all[$name])) {
      throw new \InvalidArgumentException(sprintf('Unknown merchant feed attribute "%s".', $name));
    }
    return $all[$name];
  }

  /**
   * Returns the attributes a feed form can map to fields or fixed values.
   *
   * An attribute is configurable when it accepts site fields or offers more
   * than one computed source to choose from.
   *
   * @return array<string, \Drupal\commerce_merchant_feed\Feed\AttributeDefinition>
   *   The definitions, keyed by attribute name.
   */
  public static function configurable(): array {
    return array_filter(self::all(), static fn (AttributeDefinition $definition): bool => $definition->mappable && ($definition->kind !== AttributeKind::Computed || count($definition->computedSources) > 1));
  }

}

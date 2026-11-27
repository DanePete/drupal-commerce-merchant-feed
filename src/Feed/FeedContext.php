<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

/**
 * Feed-level facts a format needs besides the items.
 *
 * Built once per run from configuration and the store, so every chunk of a
 * run writes the same header columns and channel data.
 */
final class FeedContext {

  /**
   * Constructs a feed context.
   *
   * @param string $feedId
   *   The feed machine name.
   * @param string $title
   *   The channel title.
   * @param string $description
   *   The channel description.
   * @param string $siteUrl
   *   The site origin, e.g. "https://shop.example.test".
   * @param string $targetCountry
   *   The ISO 3166-1 alpha-2 target country.
   * @param string $storeCountry
   *   The ISO 3166-1 alpha-2 country of the store address.
   * @param string $sellerName
   *   The seller name.
   * @param string $currencyCode
   *   The feed currency.
   * @param string[] $columns
   *   Attribute names, in registry order, that the feed's configuration can
   *   fill. Column-based formats write exactly these.
   * @param string[] $shippingFields
   *   The "shipping" sub-attributes written, in order, when the feed carries
   *   a shipping override.
   */
  public function __construct(
    public readonly string $feedId,
    public readonly string $title,
    public readonly string $description,
    public readonly string $siteUrl,
    public readonly string $targetCountry,
    public readonly string $storeCountry,
    public readonly string $sellerName,
    public readonly string $currencyCode,
    public readonly array $columns,
    public readonly array $shippingFields = [
      'country',
      'service',
      'price',
      'min_handling_time',
      'max_handling_time',
      'min_transit_time',
      'max_transit_time',
    ],
  ) {}

}

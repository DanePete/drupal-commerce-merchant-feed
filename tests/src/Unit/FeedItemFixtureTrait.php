<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Feed\FeedContext;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_price\Price;

/**
 * Builds made-up items and contexts for format tests.
 */
trait FeedItemFixtureTrait {

  /**
   * Returns a fully populated item.
   */
  protected function item(): FeedItem {
    $item = new FeedItem(7, 3, 'ACME-ANVIL-RED', 'en');
    $item->set('id', 'ACME-ANVIL-RED')
      ->set('title', 'Acme anvil, red & "heavy" <50 kg>')
      ->set('description', 'Forged steel anvil.')
      ->set('link', 'https://shop.example.test/product/3?v=7')
      ->set('image_link', 'https://shop.example.test/files/anvil.png')
      ->set('additional_image_link', [
        'https://shop.example.test/files/side.png',
        'https://shop.example.test/files/a,b.png',
      ])
      ->set('availability', 'preorder')
      ->set('availability_date', gmmktime(9, 30, 0, 1, 15, 2027))
      ->set('brand', 'Acme')
      ->set('gtin', '012345678905')
      ->set('mpn', 'AN-50-R')
      ->set('identifier_exists', TRUE)
      ->set('condition', 'new')
      ->set('adult', FALSE)
      ->set('color', 'Red')
      ->set('size', '50 kg')
      ->set('item_group_id', 'product-3')
      ->set('product_type', 'Tools > Anvils')
      ->set('shipping_weight', ['value' => '52.5', 'unit' => 'kg'])
      ->set('product_weight', ['value' => '50', 'unit' => 'kg'])
      ->set('min_handling_time', 1)
      ->set('max_handling_time', 3)
      ->set('shipping', [[
        'country' => 'US',
        'service' => 'Freight',
        'price' => new Price('49.00', 'USD'),
        'min_handling_time' => 1,
        'max_handling_time' => 3,
        'min_transit_time' => 2,
        'max_transit_time' => 5,
      ],
      ])
      ->set('custom_label_0', 'Winter')
      ->set('native_commerce', TRUE)
      ->setVariantOptions(['Color' => 'Red']);
    $item->setPrices(new Price('129.00', 'USD'), new Price('99.50', 'USD'));
    return $item;
  }

  /**
   * Returns a feed context with the given columns.
   *
   * @param string[] $columns
   *   The columns.
   */
  protected function context(array $columns = []): FeedContext {
    return new FeedContext(
      feedId: 'acme_us',
      title: 'Acme & Sons',
      description: 'Anvils <and> more',
      siteUrl: 'https://shop.example.test',
      targetCountry: 'US',
      storeCountry: 'US',
      sellerName: 'Acme Anvils',
      currencyCode: 'USD',
      columns: $columns,
    );
  }

}

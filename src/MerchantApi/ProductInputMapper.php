<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Feed\AttributeRegistry;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_price\Price;

/**
 * Maps a validated feed item to a Merchant API v1 ProductInput.
 *
 * @see https://developers.google.com/merchant/api/reference/rest/products_v1/accounts.productInputs
 * @see https://developers.google.com/merchant/api/reference/rest/products_v1/ProductAttributes
 */
final class ProductInputMapper {

  /**
   * Feed attribute names and their ProductAttributes field, for plain values.
   */
  private const SCALARS = [
    'title' => 'title',
    'description' => 'description',
    'link' => 'link',
    'image_link' => 'imageLink',
    'brand' => 'brand',
    'mpn' => 'mpn',
    'color' => 'color',
    'size' => 'size',
    'material' => 'material',
    'pattern' => 'pattern',
    'item_group_id' => 'itemGroupId',
    'google_product_category' => 'googleProductCategory',
    'shipping_label' => 'shippingLabel',
    'transit_time_label' => 'transitTimeLabel',
    'custom_label_0' => 'customLabel0',
    'custom_label_1' => 'customLabel1',
    'custom_label_2' => 'customLabel2',
    'custom_label_3' => 'customLabel3',
    'custom_label_4' => 'customLabel4',
  ];

  /**
   * Feed enum attributes and their ProductAttributes field (upper-case enum).
   */
  private const ENUMS = [
    'availability' => 'availability',
    'condition' => 'condition',
    'age_group' => 'ageGroup',
    'gender' => 'gender',
  ];

  /**
   * Builds the ProductInput for an item.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  public function map(FeedItem $item, MerchantFeedInterface $feed): array {
    $attributes = [];
    foreach (self::SCALARS as $name => $field) {
      if ($item->has($name)) {
        $attributes[$field] = (string) $item->get($name);
      }
    }
    foreach (self::ENUMS as $name => $field) {
      if ($item->has($name)) {
        $attributes[$field] = strtoupper((string) $item->get($name));
      }
    }
    if ($item->has('additional_image_link')) {
      $attributes['additionalImageLinks'] = array_values((array) $item->get('additional_image_link'));
    }
    if ($item->has('gtin')) {
      $attributes['gtins'] = [(string) $item->get('gtin')];
    }
    if ($item->has('product_type')) {
      $attributes['productTypes'] = [(string) $item->get('product_type')];
    }
    foreach (['identifier_exists' => 'identifierExists', 'adult' => 'adult'] as $name => $field) {
      if (is_bool($item->get($name))) {
        $attributes[$field] = $item->get($name);
      }
    }
    if (is_int($item->get('availability_date'))) {
      $attributes['availabilityDate'] = gmdate('Y-m-d\TH:i:s\Z', $item->get('availability_date'));
    }
    foreach (['shipping_weight' => 'shippingWeight', 'product_weight' => 'productWeight'] as $name => $field) {
      $weight = $item->get($name);
      if (is_array($weight) && isset($weight['value'], $weight['unit'])) {
        $attributes[$field] = ['value' => (float) $weight['value'], 'unit' => (string) $weight['unit']];
      }
    }
    foreach (['min_handling_time' => 'minHandlingTime', 'max_handling_time' => 'maxHandlingTime'] as $name => $field) {
      if (is_int($item->get($name))) {
        $attributes[$field] = (string) $item->get($name);
      }
    }
    if ($item->getPrice()) {
      $attributes['price'] = self::price($item->getPrice());
    }
    if ($item->getSalePrice()) {
      $attributes['salePrice'] = self::price($item->getSalePrice());
    }
    foreach ((array) $item->get('shipping') as $rate) {
      if (is_array($rate)) {
        $attributes['shipping'][] = $this->shipping($rate);
      }
    }

    $payload = [
      'offerId' => (string) $item->get('id'),
      'contentLanguage' => $feed->getGoogleContentLanguage(),
      'feedLabel' => $feed->getFeedLabel(),
      'productAttributes' => $attributes,
    ];

    $custom = [];
    if (is_bool($item->get('native_commerce'))) {
      // A custom attribute group, as Google's Universal Commerce Protocol
      // guide shows; see
      // https://developers.google.com/merchant/ucp/guides/overview/merchant-center
      // The checkout program is open to selected merchants only, and the
      // group is replaced as a whole on every upload.
      $custom[] = [
        'name' => 'native_commerce',
        'groupValues' => [
          ['name' => 'checkout_eligibility', 'value' => $item->get('native_commerce') ? 'true' : 'false'],
        ],
      ];
    }
    // Attributes added by subscribers that the registry does not know travel
    // as custom attributes, as in the XML feed.
    $known = AttributeRegistry::all();
    $extra = array_diff_key($item->getValues(), $known);
    ksort($extra);
    foreach ($extra as $name => $value) {
      if (is_scalar($value) && preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
        $custom[] = ['name' => $name, 'value' => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value];
      }
    }
    if ($custom) {
      $payload['customAttributes'] = $custom;
    }
    return $payload;
  }

  /**
   * Returns a stable hash of what would be sent, to skip unchanged items.
   *
   * The data source is part of the hash so moving a feed to another data
   * source sends again everything.
   *
   * @param array<string, mixed> $payload
   *   The ProductInput payload.
   * @param string $data_source
   *   The data source name.
   */
  public static function hash(array $payload, string $data_source): string {
    $canonical = self::canonical($payload);
    return hash('sha256', $data_source . "\n" . json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
  }

  /**
   * Converts a price into the API's micros form.
   *
   * @return array{amountMicros: string, currencyCode: string}
   *   The Price message.
   */
  public static function price(Price $price): array {
    return [
      'amountMicros' => bcmul($price->getNumber(), '1000000', 0),
      'currencyCode' => $price->getCurrencyCode(),
    ];
  }

  /**
   * Maps one shipping rate.
   *
   * @param array<string, mixed> $rate
   *   The rate.
   *
   * @return array<string, mixed>
   *   The Shipping message.
   */
  private function shipping(array $rate): array {
    $shipping = ['country' => (string) $rate['country']];
    if (!empty($rate['service'])) {
      $shipping['service'] = (string) $rate['service'];
    }
    if (($rate['price'] ?? NULL) instanceof Price) {
      $shipping['price'] = self::price($rate['price']);
    }
    $times = [
      'min_handling_time' => 'minHandlingTime',
      'max_handling_time' => 'maxHandlingTime',
      'min_transit_time' => 'minTransitTime',
      'max_transit_time' => 'maxTransitTime',
    ];
    foreach ($times as $name => $field) {
      if (isset($rate[$name]) && is_int($rate[$name])) {
        $shipping[$field] = (string) $rate[$name];
      }
    }
    return $shipping;
  }

  /**
   * Sorts associative arrays recursively so equal payloads hash equally.
   */
  private static function canonical(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (!array_is_list($value)) {
      ksort($value);
    }
    return array_map([self::class, 'canonical'], $value);
  }

}

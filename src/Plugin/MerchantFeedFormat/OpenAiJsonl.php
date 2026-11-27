<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat;

use Drupal\commerce_merchant_feed\Attribute\MerchantFeedFormat;
use Drupal\commerce_merchant_feed\Feed\FeedContext;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatBase;
use Drupal\commerce_price\Price;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * OpenAI product feed, one JSON record per line.
 *
 * OpenAI's current schema names fields differently from Google (item_id,
 * url, image_url, seller_name, target_countries...), so a Google feed is not
 * a drop-in replacement; this format writes OpenAI's own field names.
 *
 * @see https://developers.openai.com/commerce/specs/file-upload/products
 */
#[MerchantFeedFormat(
  id: 'openai_jsonl',
  label: new TranslatableMarkup('OpenAI product feed (JSONL)'),
  description: new TranslatableMarkup('For ChatGPT product discovery: hosted URL, SFTP or manual upload.'),
  filename: 'openai.jsonl',
  mimeType: 'application/x-ndjson; charset=utf-8',
)]
final class OpenAiJsonl extends FeedFormatBase {

  /**
   * {@inheritdoc}
   */
  public function header(FeedContext $context): string {
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function item(FeedItem $item, FeedContext $context): string {
    $record = $this->record($item, $context);
    array_walk_recursive($record, static function (mixed &$value): void {
      if (is_string($value)) {
        $value = self::sanitize($value);
      }
    });
    return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
  }

  /**
   * {@inheritdoc}
   *
   * OpenAI rejects a row without a brand, even where Google accepts
   * identifier_exists "no" instead.
   */
  public function requiredAttributes(): array {
    return ['brand'];
  }

  /**
   * {@inheritdoc}
   */
  public function footer(FeedContext $context): string {
    return '';
  }

  /**
   * Builds the record for one item.
   *
   * @return array<string, mixed>
   *   The record; fields without a value are omitted, as OpenAI asks.
   */
  public function record(FeedItem $item, FeedContext $context): array {
    $availability = (string) $item->get('availability');
    $record = [
      'item_id' => $item->get('id'),
      'title' => $item->get('title'),
      'description' => $item->get('description'),
      'url' => $item->get('link'),
      'brand' => $item->get('brand'),
      'seller_name' => $context->sellerName,
      'image_url' => $item->get('image_link'),
      'additional_image_urls' => $item->get('additional_image_link'),
      'availability' => $availability === 'preorder' ? 'pre_order' : ($availability !== '' ? $availability : 'unknown'),
      'price' => $item->getPrice() ? $this->money($item->getPrice()) : NULL,
      'sale_price' => $item->getSalePrice() ? $this->money($item->getSalePrice()) : NULL,
      'target_countries' => [$context->targetCountry],
      'store_country' => $context->storeCountry,
      'gtin' => $item->get('gtin'),
      'mpn' => $item->get('mpn'),
      'condition' => $item->get('condition'),
      'product_category' => $item->get('product_type'),
      'material' => $item->get('material'),
      'color' => $item->get('color'),
      'size' => $item->get('size'),
      'gender' => $item->get('gender'),
      'age_group' => $item->get('age_group'),
    ];

    $group_id = $item->get('item_group_id');
    if ($group_id !== NULL && $group_id !== $item->get('id')) {
      $record['group_id'] = $group_id;
      $record['listing_has_variations'] = TRUE;
      $options = $item->getVariantOptions();
      if ($options) {
        $record['variant_dict'] = $options;
      }
    }

    $weight = $item->get('product_weight');
    if (is_array($weight) && isset($weight['value'], $weight['unit'])) {
      $record['weight'] = $weight['value'];
      $record['item_weight_unit'] = $weight['unit'];
    }

    foreach ((array) $item->get('shipping') as $rate) {
      if (is_array($rate) && ($rate['price'] ?? NULL) instanceof Price) {
        $record['shipping_price'] = $this->money($rate['price']);
        break;
      }
    }

    return array_filter($record, static fn ($value): bool => $value !== NULL && $value !== '' && $value !== []);
  }

}

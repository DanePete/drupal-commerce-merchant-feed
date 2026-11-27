<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\OpenAiJsonl;
use Drupal\commerce_price\Price;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the OpenAI feed against OpenAI's product feed schema.
 *
 * @see https://developers.openai.com/commerce/specs/file-upload/products
 */
#[CoversClass(OpenAiJsonl::class)]
#[Group('commerce_merchant_feed')]
final class OpenAiJsonlTest extends UnitTestCase {

  use FeedItemFixtureTrait;

  /**
   * Returns the format plugin.
   */
  protected function format(): OpenAiJsonl {
    return new OpenAiJsonl([], 'openai_jsonl', [
      'label' => 'OpenAI',
      'filename' => 'openai.jsonl',
      'mimeType' => 'application/x-ndjson',
    ]);
  }

  /**
   * A record carries OpenAI's required fields under OpenAI's names.
   */
  public function testRequiredFields(): void {
    $line = $this->format()->item($this->item(), $this->context());
    $this->assertStringEndsWith("\n", $line);
    $this->assertSame(1, substr_count($line, "\n"), 'One record per line.');
    $record = json_decode($line, TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ([
      'item_id',
      'title',
      'description',
      'url',
      'brand',
      'seller_name',
      'image_url',
      'availability',
      'price',
      'target_countries',
      'store_country',
    ] as $field) {
      $this->assertArrayHasKey($field, $record, $field . ' is present.');
    }
    $this->assertSame('ACME-ANVIL-RED', $record['item_id']);
    $this->assertSame('https://shop.example.test/product/3?v=7', $record['url']);
    $this->assertSame('pre_order', $record['availability'], 'Google "preorder" is OpenAI "pre_order".');
    $this->assertSame('129.00 USD', $record['price']);
    $this->assertSame('99.50 USD', $record['sale_price']);
    $this->assertSame(['US'], $record['target_countries']);
    $this->assertSame('Acme Anvils', $record['seller_name']);
    $this->assertSame('Tools > Anvils', $record['product_category']);
  }

  /**
   * Variants carry a group, the variant flag and the selected options.
   */
  public function testVariants(): void {
    $record = $this->format()->record($this->item(), $this->context());
    $this->assertSame('product-3', $record['group_id']);
    $this->assertTrue($record['listing_has_variations']);
    $this->assertSame(['Color' => 'Red'], $record['variant_dict']);
    $this->assertSame('50', $record['weight']);
    $this->assertSame('kg', $record['item_weight_unit']);
    $this->assertSame('49.00 USD', $record['shipping_price']);
  }

  /**
   * Empty values are omitted, and unknown availability is explicit.
   */
  public function testMinimalRecord(): void {
    $item = new FeedItem(1, 1, 'ACME-1', 'en');
    $item->set('id', 'ACME-1')->set('title', 'Anvil');
    $item->setPrices(new Price('5.00', 'USD'));
    $record = $this->format()->record($item, $this->context());
    $this->assertSame('unknown', $record['availability']);
    $this->assertArrayNotHasKey('group_id', $record);
    $this->assertArrayNotHasKey('brand', $record);
    $this->assertArrayNotHasKey('sale_price', $record);
  }

}

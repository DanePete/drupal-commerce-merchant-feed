<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\MerchantApi\ProductInputMapper;
use Drupal\commerce_price\Price;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks ProductInput payloads against the Merchant API v1 reference.
 *
 * @see https://developers.google.com/merchant/api/reference/rest/products_v1/ProductAttributes
 */
#[CoversClass(ProductInputMapper::class)]
#[Group('commerce_merchant_feed')]
final class ProductInputMapperTest extends UnitTestCase {

  use FeedItemFixtureTrait;

  /**
   * Returns a feed stub.
   */
  protected function feed(): MerchantFeedInterface {
    $feed = $this->createStub(MerchantFeedInterface::class);
    $feed->method('getGoogleContentLanguage')->willReturn('en');
    $feed->method('getFeedLabel')->willReturn('US');
    return $feed;
  }

  /**
   * The payload uses the API's field names, enums and micros.
   */
  public function testPayload(): void {
    $payload = (new ProductInputMapper())->map($this->item(), $this->feed());
    $this->assertSame('ACME-ANVIL-RED', $payload['offerId']);
    $this->assertSame('en', $payload['contentLanguage']);
    $this->assertSame('US', $payload['feedLabel']);
    $attributes = $payload['productAttributes'];
    $this->assertSame(['amountMicros' => '129000000', 'currencyCode' => 'USD'], $attributes['price']);
    $this->assertSame(['amountMicros' => '99500000', 'currencyCode' => 'USD'], $attributes['salePrice']);
    $this->assertSame('PREORDER', $attributes['availability']);
    $this->assertSame('NEW', $attributes['condition']);
    $this->assertSame('2027-01-15T09:30:00Z', $attributes['availabilityDate']);
    $this->assertSame(['012345678905'], $attributes['gtins']);
    $this->assertSame(['Tools > Anvils'], $attributes['productTypes']);
    $this->assertTrue($attributes['identifierExists']);
    $this->assertFalse($attributes['adult']);
    $this->assertSame(['value' => 52.5, 'unit' => 'kg'], $attributes['shippingWeight']);
    $this->assertSame('1', $attributes['minHandlingTime'], 'int64 fields travel as strings.');
    $this->assertSame('product-3', $attributes['itemGroupId']);
    $this->assertSame([
      'country' => 'US',
      'service' => 'Freight',
      'price' => ['amountMicros' => '49000000', 'currencyCode' => 'USD'],
      'minHandlingTime' => '1',
      'maxHandlingTime' => '3',
      'minTransitTime' => '2',
      'maxTransitTime' => '5',
    ], $attributes['shipping'][0]);
    $this->assertCount(2, $attributes['additionalImageLinks']);
    $this->assertSame('Winter', $attributes['customLabel0']);
    $this->assertSame([
      'name' => 'native_commerce',
      'groupValues' => [['name' => 'checkout_eligibility', 'value' => 'true']],
    ], $payload['customAttributes'][0], 'native_commerce is the custom attribute group Google documents.');
  }

  /**
   * Micros are exact, without floating point.
   */
  public function testMicros(): void {
    $this->assertSame('1999990000', ProductInputMapper::price(new Price('1999.99', 'USD'))['amountMicros']);
    $this->assertSame('1500', ProductInputMapper::price(new Price('0.0015', 'USD'))['amountMicros']);
    $this->assertSame('1200000000', ProductInputMapper::price(new Price('1200', 'JPY'))['amountMicros']);
  }

  /**
   * The hash ignores key order and changes with content or data source.
   */
  public function testHash(): void {
    $a = ['offerId' => 'A', 'productAttributes' => ['title' => 'T', 'brand' => 'B', 'gtins' => ['1', '2']]];
    $b = ['productAttributes' => ['brand' => 'B', 'gtins' => ['1', '2'], 'title' => 'T'], 'offerId' => 'A'];
    $this->assertSame(ProductInputMapper::hash($a, 'accounts/1/dataSources/2'), ProductInputMapper::hash($b, 'accounts/1/dataSources/2'));
    $this->assertNotSame(ProductInputMapper::hash($a, 'accounts/1/dataSources/2'), ProductInputMapper::hash($a, 'accounts/1/dataSources/3'));
    $c = $a;
    $c['productAttributes']['gtins'] = ['2', '1'];
    $this->assertNotSame(ProductInputMapper::hash($a, 'x'), ProductInputMapper::hash($c, 'x'), 'List order matters.');
  }

  /**
   * Unknown attributes become custom attributes.
   */
  public function testCustomAttributes(): void {
    $item = $this->item()->set('excluded_destination', 'Display_ads')->set('native_commerce', NULL);
    $payload = (new ProductInputMapper())->map($item, $this->feed());
    $this->assertSame([['name' => 'excluded_destination', 'value' => 'Display_ads']], $payload['customAttributes']);
  }

}

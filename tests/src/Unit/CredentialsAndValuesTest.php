<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Event\ShippingTimesEvent;
use Drupal\commerce_merchant_feed\Feed\AttributeRegistry;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\Feed\ValueExtractor;
use Drupal\commerce_merchant_feed\Install\Requirements\CommerceMerchantFeedRequirements;
use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the small value objects and checks.
 */
#[CoversClass(CredentialsLoader::class)]
#[CoversClass(FeedItem::class)]
#[CoversClass(ShippingTimesEvent::class)]
#[CoversClass(AttributeRegistry::class)]
#[CoversClass(ValueExtractor::class)]
#[CoversClass(CommerceMerchantFeedRequirements::class)]
#[CoversClass(FeedRunner::class)]
#[Group('commerce_merchant_feed')]
final class CredentialsAndValuesTest extends UnitTestCase {

  /**
   * Only service account keys with a PEM key pass.
   */
  public function testCredentialProblems(): void {
    $this->assertSame('the key value is empty.', CredentialsLoader::problem(' '));
    $this->assertStringContainsString('not JSON', (string) CredentialsLoader::problem('AIzaSyNotAKey'));
    $this->assertStringContainsString('not a service account key', (string) CredentialsLoader::problem('{"type":"external_account","credential_source":{"url":"http://169.254.169.254/"}}'));
    $this->assertStringContainsString('"client_email"', (string) CredentialsLoader::problem('{"type":"service_account","private_key":"-----BEGIN PRIVATE KEY-----"}'));
    $this->assertStringContainsString('PEM', (string) CredentialsLoader::problem('{"type":"service_account","client_email":"a@example.test","private_key":"abc"}'));
    $this->assertNull(CredentialsLoader::problem('{"type":"service_account","client_email":"a@example.test","private_key":"-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n"}'));
  }

  /**
   * Prices are set once and never through set().
   */
  public function testFeedItemPriceLock(): void {
    $item = new FeedItem(1, 1, 'A', 'en');
    $item->setPrices(new Price('1.00', 'USD'));
    $this->assertTrue($item->has('price'));
    try {
      $item->set('price', new Price('0.50', 'USD'));
      $this->fail('set() must refuse prices.');
    }
    catch (\LogicException) {
    }
    $this->expectException(\LogicException::class);
    $item->setPrices(new Price('0.50', 'USD'));
  }

  /**
   * Empty values unset an attribute.
   */
  public function testFeedItemEmptyValues(): void {
    $item = (new FeedItem(1, 1, 'A', 'en'))->set('brand', 'Acme')->set('color', '');
    $this->assertSame(['brand' => 'Acme'], $item->getValues());
    $item->remove('brand');
    $this->assertFalse($item->has('brand'));
  }

  /**
   * Shipping times refuse impossible ranges.
   */
  public function testShippingTimesRanges(): void {
    $event = new ShippingTimesEvent($this->createStub(MerchantFeedInterface::class), $this->createStub(ProductVariationInterface::class), 'in_stock', 1, 2);
    $event->setHandlingTime(0, 0);
    $this->assertSame(0, $event->getMinHandlingTime());
    $event->setTransitTime(NULL, 4);
    $this->assertSame(4, $event->getMaxTransitTime());
    $this->expectException(\InvalidArgumentException::class);
    $event->setTransitTime(5, 4);
  }

  /**
   * The registry is ordered and complete, and URLs resolve against the site.
   */
  public function testRegistryAndUrls(): void {
    $names = array_keys(AttributeRegistry::all());
    $this->assertSame(['id', 'title', 'description', 'link', 'image_link'], array_slice($names, 0, 5));
    $this->assertArrayNotHasKey('price', AttributeRegistry::configurable(), 'Prices cannot be mapped.');
    $this->assertArrayHasKey('id', AttributeRegistry::configurable());
    $this->assertSame('https://shop.example.test/a.png', ValueExtractor::absolute('/a.png', 'https://shop.example.test/'));
    $this->assertSame('https://cdn.example.test/a.png', ValueExtractor::absolute('//cdn.example.test/a.png', 'https://shop.example.test'));
    $this->assertSame('https://cdn.example.test/a.png', ValueExtractor::absolute('https://cdn.example.test/a.png', 'https://shop.example.test'));
    // A site in a subdirectory: a web request generates paths with the base
    // path, Drush without --uri generates them without; both resolve to the
    // same public URL, never to a doubled base path.
    $this->assertSame('https://example.test/shop/product/1', ValueExtractor::absolute('/shop/product/1', 'https://example.test/shop'));
    $this->assertSame('https://example.test/shop/product/1', ValueExtractor::absolute('/product/1', 'https://example.test/shop/'));
    $this->assertSame('https://example.test/shop', ValueExtractor::absolute('/shop', 'https://example.test/shop'));
    $this->assertSame('https://example.test/shop/shopping/1', ValueExtractor::absolute('/shopping/1', 'https://example.test/shop'));
    $this->assertTrue(ValueExtractor::supports(AttributeRegistry::get('image_link')->kind, 'entity_reference', 'media'));
    $this->assertFalse(ValueExtractor::supports(AttributeRegistry::get('image_link')->kind, 'entity_reference', 'taxonomy_term'));
    $this->assertFalse(ValueExtractor::supports(AttributeRegistry::get('gtin')->kind, 'integer'), 'An integer field would lose leading zeros.');
    $this->expectException(\InvalidArgumentException::class);
    AttributeRegistry::get('nope');
  }

  /**
   * With xmlwriter and openssl present, installing raises nothing.
   */
  public function testInstallRequirements(): void {
    $this->assertSame([], CommerceMerchantFeedRequirements::getRequirements());
  }

  /**
   * Google's issues map on to one status, worst first.
   */
  public function testGoogleStatusDerivation(): void {
    $approved = ['destinationStatuses' => [['approvedCountries' => ['US']]]];
    $this->assertSame(SyncStore::GOOGLE_APPROVED, FeedRunner::googleStatus($approved)['status']);
    $this->assertSame(SyncStore::GOOGLE_PENDING, FeedRunner::googleStatus([
      'destinationStatuses' => [['pendingCountries' => ['US']]],
    ])['status']);
    $this->assertSame(SyncStore::GOOGLE_APPROVED, FeedRunner::googleStatus([])['status'], 'No issues and no destinations reads as approved.');
    $demoted = $approved + [
      'itemLevelIssues' => [
        ['severity' => 'NOT_IMPACTED'],
        ['severity' => 'DEMOTED', 'description' => '<b>Low</b> quality'],
      ],
    ];
    $result = FeedRunner::googleStatus($demoted);
    $this->assertSame(SyncStore::GOOGLE_LIMITED, $result['status']);
    $this->assertSame('Low quality', $result['issues'][1]['description'], 'Markup in Google text is stripped.');
    $disapproved = ['itemLevelIssues' => [['severity' => 'DEMOTED'], ['severity' => 'DISAPPROVED']]];
    $this->assertSame(SyncStore::GOOGLE_DISAPPROVED, FeedRunner::googleStatus($disapproved)['status']);
  }

}

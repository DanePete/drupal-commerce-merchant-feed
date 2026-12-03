<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Exception\PriceGuardException;
use Drupal\commerce_merchant_feed\Feed\ItemBuilder;
use Drupal\commerce_merchant_feed\Price\FeedPrice;
use Drupal\commerce_merchant_feed\Price\FeedPriceResolver;
use Drupal\commerce_merchant_feed_test\Resolver\TestPriceResolver;
use Drupal\commerce_price\Price;
use Drupal\Core\Session\UserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves the feed publishes the anonymous visitor's price.
 *
 * The scenarios are the ways a dealer's negotiated price could reach a
 * public feed: a resolver reading the current user, the session, a cookie;
 * and what the guard cannot see (a per-process memo), which the queue worker
 * avoids by waiting out logged-in requests (IsolationTest).
 */
#[CoversClass(FeedPriceResolver::class)]
#[CoversClass(ItemBuilder::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class PriceGuardTest extends MerchantFeedKernelTestBase {

  /**
   * Builds one variation with a resolver mode and returns its item price.
   *
   * @return string
   *   The published price number, or the issue code of a refusal.
   */
  protected function feedPrice(string $mode, bool $probe = FALSE): string {
    \Drupal::state()->set(TestPriceResolver::STATE, $mode);
    $variation = $this->firstVariation($this->createProduct());
    $result = $this->build($this->createFeed(['id' => 'acme_' . $this->skuCounter, 'price' => ['probe' => $probe]]), $variation);
    if ($result->item === NULL) {
      return implode(', ', $this->codes($result));
    }
    return (string) $result->item->getPrice()?->getNumber();
  }

  /**
   * Resolves a variation's guarded prices.
   */
  protected function resolve(string $mode, bool $probe = TRUE, ?Price $price = NULL, ?Price $list_price = NULL): FeedPrice|string {
    \Drupal::state()->set(TestPriceResolver::STATE, $mode);
    $values = ['price' => $price ?? new Price('19.99', 'USD')];
    if ($list_price !== NULL) {
      $values['list_price'] = $list_price;
    }
    $variation = $this->firstVariation($this->createProduct([], [$values]));
    $feed = $this->createFeed([
      'id' => 'acme_' . $this->skuCounter,
      'price' => ['use_list_price' => TRUE, 'probe' => $probe],
    ]);
    try {
      return $this->container->get('commerce_merchant_feed.price_resolver')->resolve($variation, $feed, $this->store);
    }
    catch (PriceGuardException $e) {
      return $e->issueCode;
    }
  }

  /**
   * Returns the codes of a FeedPrice's warnings.
   *
   * @return string[]
   *   The codes.
   */
  protected function warnings(FeedPrice $prices): array {
    return array_map(static fn ($issue): string => $issue->code, $prices->issues);
  }

  /**
   * The anonymous price is used, even when the current user is an admin.
   */
  public function testAnonymousPriceWhileAdminIsLoggedIn(): void {
    // The base class makes an administrator the current user, as when an
    // admin presses "Generate now".
    $this->assertTrue(\Drupal::currentUser()->isAuthenticated());
    $prices = $this->resolve('context');
    $this->assertInstanceOf(FeedPrice::class, $prices);
    $this->assertSame('19.99', $prices->price->getNumber(), 'The anonymous customer pays the full price.');
    $this->assertNull($prices->salePrice);
    $this->assertSame([], $prices->issues);
    $this->assertTrue(\Drupal::currentUser()->isAuthenticated(), 'The current user is switched back afterwards.');
  }

  /**
   * A resolver that reads the current user publishes the anonymous price.
   *
   * The account switch already makes it see an anonymous user; the probe
   * only reports the resolver's style.
   */
  public function testResolverReadingCurrentUserIsReported(): void {
    $prices = $this->resolve('leaky');
    $this->assertInstanceOf(FeedPrice::class, $prices);
    $this->assertSame('19.99', $prices->price->getNumber());
    $this->assertSame(['price_reads_current_user'], $this->warnings($prices));

    $prices = $this->resolve('throw');
    $this->assertInstanceOf(FeedPrice::class, $prices);
    $this->assertSame('19.99', $prices->price->getNumber());
    $this->assertSame(['price_probe_failed'], $this->warnings($prices));

    // Without the probe, still the anonymous price, and no warning.
    $prices = $this->resolve('leaky', FALSE);
    $this->assertInstanceOf(FeedPrice::class, $prices);
    $this->assertSame('19.99', $prices->price->getNumber());
    $this->assertSame([], $prices->issues);
  }

  /**
   * A resolver reading the session sees the clean build request.
   *
   * Not the admin's or dealer's session that started the run.
   */
  public function testSessionPricingDoesNotLeak(): void {
    $session = $this->container->get('request_stack')->getMainRequest()->getSession();
    $session->set('dealer', TRUE);
    \Drupal::state()->set(TestPriceResolver::STATE, 'session');
    // The dealer's own page would show the dealer price.
    $variation = $this->firstVariation($this->createProduct());
    $page_price = $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', new Context(new UserSession(['uid' => 5]), $this->store));
    $this->assertSame('18.99', $page_price->getNumber());

    $this->assertSame('19.99', $this->feedPrice('session'), 'The feed gets the public price.');
  }

  /**
   * A resolver reading a cookie sees none.
   */
  public function testCookiePricingDoesNotLeak(): void {
    $this->container->get('request_stack')->getMainRequest()->cookies->set('dealer', '1');
    $this->assertSame('19.99', $this->feedPrice('cookie'));
  }

  /**
   * A resolver that fails leaves the item out with price_unavailable.
   */
  public function testFailingResolver(): void {
    \Drupal::state()->set(TestPriceResolver::FAIL_SKU, 'ACME-0001');
    $this->assertSame('price_unavailable', $this->feedPrice('fail_sku'));
    \Drupal::state()->set(TestPriceResolver::FAIL_SKU, 'ACME-0002');
    $this->assertSame('price_unavailable', $this->feedPrice('error_sku'), 'A PHP \Error too.');
  }

  /**
   * Wrong currencies and non-positive prices are refused.
   */
  public function testUnpublishablePrices(): void {
    $this->assertSame('price_currency', $this->resolve('', TRUE, new Price('19.99', 'EUR')));
    $this->assertSame('price_not_positive', $this->resolve('', TRUE, new Price('0', 'USD')));
    // Positive, but zero once rounded to the currency: "0.00 USD" must not
    // be published.
    $this->assertSame('price_not_positive', $this->resolve('', TRUE, new Price('0.004', 'USD')));
  }

  /**
   * A higher list price becomes the regular price, when enabled.
   */
  public function testListPrice(): void {
    $prices = $this->resolve('', TRUE, new Price('15.555', 'USD'), new Price('20', 'USD'));
    $this->assertInstanceOf(FeedPrice::class, $prices);
    $this->assertSame('20.00', $prices->price->getNumber(), 'The list price is rounded to the currency.');
    $this->assertSame('15.56', $prices->salePrice?->getNumber(), 'The resolved price is the sale price, rounded half up.');

    $prices = $this->resolve('', TRUE, new Price('15', 'USD'), new Price('12', 'USD'));
    $this->assertInstanceOf(FeedPrice::class, $prices);
    $this->assertSame('15.00', $prices->price->getNumber());
    $this->assertNull($prices->salePrice, 'A lower list price is not a sale.');

    // Off by default: a list price is often a price never charged.
    $variation = $this->firstVariation($this->createProduct([], [['list_price' => new Price('30', 'USD')]]));
    $result = $this->build($this->createFeed(['id' => 'acme_default']), $variation);
    $this->assertSame('19.99', $result->item?->getPrice()?->getNumber());
    $this->assertNull($result->item->getSalePrice());
  }

  /**
   * The probe's warning reaches the item end to end; the item is included.
   */
  public function testProbeWarningInTheFeed(): void {
    \Drupal::state()->set(TestPriceResolver::STATE, 'leaky');
    $variation = $this->firstVariation($this->createProduct());
    $result = $this->build($this->createFeed(['price' => ['probe' => TRUE]]), $variation);
    $this->assertTrue($result->isIncluded());
    $this->assertSame('19.99', $result->item?->getPrice()?->getNumber());
    $this->assertContains('price_reads_current_user', $this->codes($result));
  }

}

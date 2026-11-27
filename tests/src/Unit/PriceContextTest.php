<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Price\FeedPriceResolver;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Resolver\ChainPriceResolverInterface;
use Drupal\commerce_price\RounderInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * On Commerce 4 the price Context comes from commerce_store.current_context.
 *
 * Commerce 4 builds storefront contexts there and dispatches
 * ContextCreateEvent, so modules can add data resolvers rely on. The feed
 * takes the same path when the service exists (it does not on Commerce 3).
 */
#[CoversClass(FeedPriceResolver::class)]
#[Group('commerce_merchant_feed')]
final class PriceContextTest extends UnitTestCase {

  /**
   * The Context the resolver chain received.
   */
  protected ?Context $seen = NULL;

  /**
   * Resolves a price with the given current-context service.
   */
  protected function resolveWith(mixed $current_context): Price {
    $chain = $this->createStub(ChainPriceResolverInterface::class);
    $chain->method('resolve')->willReturnCallback(function ($entity, $quantity, Context $context): Price {
      $this->seen = $context;
      return new Price('19.99', 'USD');
    });
    $rounder = $this->createStub(RounderInterface::class);
    $rounder->method('round')->willReturnArgument(0);
    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1795564800);
    $resolver = new FeedPriceResolver($chain, $rounder, $this->createStub(AccountSwitcherInterface::class), $time, NULL, $current_context);

    $variation = $this->createStub(ProductVariationInterface::class);
    $variation->method('hasField')->willReturn(FALSE);
    $feed = $this->createStub(MerchantFeedInterface::class);
    $feed->method('id')->willReturn('acme_us');
    $feed->method('getCurrencyCode')->willReturn('USD');
    $feed->method('getPriceAdjustmentTypes')->willReturn([]);
    return $resolver->resolve($variation, $feed, $this->createStub(StoreInterface::class))->price;
  }

  /**
   * The current-context service's Context, with its event data, is used.
   */
  public function testCommerceFourContext(): void {
    $service = new class() {

      /**
       * Mimics CurrentContext::getContext() after ContextCreateEvent.
       *
       * @param \Drupal\commerce_store\Entity\StoreInterface $store
       *   The store.
       * @param array<string, mixed> $data
       *   The data.
       */
      public function getContext(StoreInterface $store, array $data): Context {
        return new Context(new AnonymousUserSession(), $store, 1795564800, $data + ['price_list' => 'public']);
      }

    };
    $this->assertSame('19.99', $this->resolveWith($service)->getNumber());
    $this->assertSame('public', $this->seen?->getData('price_list'), 'Data added by ContextCreateEvent subscribers reaches resolvers.');
    $this->assertSame('acme_us', $this->seen->getData(FeedPriceResolver::CONTEXT_KEY));
  }

  /**
   * A Context naming a logged-in customer is never used; Commerce 3 has none.
   */
  public function testFallbackToAnonymousContext(): void {
    $service = new class() {

      /**
       * Returns a Context for a logged-in customer, as a bad subscriber might.
       *
       * @param \Drupal\commerce_store\Entity\StoreInterface $store
       *   The store.
       * @param array<string, mixed> $data
       *   The data.
       */
      public function getContext(StoreInterface $store, array $data): Context {
        return new Context(new UserSession(['uid' => 5]), $store, 1795564800, $data);
      }

    };
    $this->resolveWith($service);
    $this->assertTrue($this->seen?->getCustomer()->isAnonymous());
    $this->resolveWith(NULL);
    $this->assertTrue($this->seen->getCustomer()->isAnonymous());
    $this->assertSame('acme_us', $this->seen->getData(FeedPriceResolver::CONTEXT_KEY));
  }

}

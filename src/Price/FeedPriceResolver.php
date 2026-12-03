<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Price;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\PriceGuardException;
use Drupal\commerce_merchant_feed\Feed\Issue;
use Drupal\commerce_order\PriceCalculatorInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Resolver\ChainPriceResolverInterface;
use Drupal\commerce_price\RounderInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Resolves the price a feed may publish: the anonymous visitor's price.
 *
 * Google compares the feed with the landing page its anonymous crawler sees,
 * and a feed is public. So a price is resolved through Commerce's resolver
 * chain with an anonymous customer in the Context AND an anonymous current
 * user (ItemBuilder also gives the build a clean request with an empty
 * session). That keeps a staff member's or dealer's negotiated price out of
 * the feed when a resolver reads the current user, the session, a cookie or
 * the client IP instead of the Context.
 *
 * It cannot see state a resolver keeps from earlier in the same process
 * (a per-request memo keyed by variation only, or a user captured in a
 * constructor). The README's "What the guard cannot see" lists these.
 *
 * The optional probe resolves again as a synthetic logged-in account. A
 * different price means a resolver reads the current user: the anonymous
 * price is still the right one to publish, so the probe only warns.
 */
final class FeedPriceResolver {

  /**
   * The user ID of the synthetic probe account. No real account has it.
   */
  public const PROBE_UID = 2147483647;

  /**
   * Context data key telling price resolvers that a feed is asking.
   */
  public const CONTEXT_KEY = 'commerce_merchant_feed';

  /**
   * Constructs the resolver.
   *
   * @param \Drupal\commerce_price\Resolver\ChainPriceResolverInterface $chainPriceResolver
   *   Commerce's price resolver chain.
   * @param \Drupal\commerce_price\RounderInterface $rounder
   *   The price rounder.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   The account switcher.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\commerce_order\PriceCalculatorInterface|null $priceCalculator
   *   Commerce's price calculator, when Commerce Order is installed.
   * @param mixed $currentContext
   *   Commerce 4's commerce_store.current_context service, when present;
   *   Commerce 3 has none.
   */
  public function __construct(
    protected ChainPriceResolverInterface $chainPriceResolver,
    protected RounderInterface $rounder,
    protected AccountSwitcherInterface $accountSwitcher,
    protected TimeInterface $time,
    protected ?PriceCalculatorInterface $priceCalculator = NULL,
    protected mixed $currentContext = NULL,
  ) {}

  /**
   * Resolves the guarded prices for a variation.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\PriceGuardException
   *   When the variation's price must not be syndicated.
   */
  public function resolve(ProductVariationInterface $variation, MerchantFeedInterface $feed, StoreInterface $store): FeedPrice {
    $issues = [];
    $price = $this->resolveField($variation, $feed, $store, 'price', $issues);
    if ($price === NULL) {
      throw new PriceGuardException('price_missing', new TranslatableMarkup('No price resolved for an anonymous customer.'));
    }
    // Checked again once rounded: 0.004 USD is positive, but would be
    // published as 0.00. The currency is checked before rounding, which
    // needs the currency to exist.
    $this->assertPublishable($price, $feed);
    $price = $this->rounder->round($price);
    $this->assertPublishable($price, $feed);

    $list_price = NULL;
    if ($feed->useListPrice() && $variation->hasField('list_price') && !$variation->get('list_price')->isEmpty()) {
      $list_price = $this->resolveField($variation, $feed, $store, 'list_price', $issues);
      if ($list_price !== NULL && $list_price->getCurrencyCode() !== $price->getCurrencyCode()) {
        $list_price = NULL;
      }
    }

    $regular = $price;
    if ($list_price !== NULL) {
      $list_price = $this->rounder->round($list_price);
      if ($list_price->greaterThan($price)) {
        $regular = $list_price;
      }
    }
    // Promotions shown on the product page: the calculated price, when
    // lower, is the sale price, so the feed matches the landing page.
    $current = $price;
    if ($feed->getPriceAdjustmentTypes() && $this->priceCalculator !== NULL) {
      $calculated = $this->calculate($variation, $feed, $store, $feed->getPriceAdjustmentTypes());
      if ($calculated !== NULL && $calculated->getCurrencyCode() === $price->getCurrencyCode() && $calculated->isPositive() && $calculated->lessThan($current)) {
        $current = $calculated;
      }
    }
    // Google wants the regular price in "price" and the lower current price
    // in "sale_price".
    return $current->lessThan($regular) ? new FeedPrice($regular, $current, $issues) : new FeedPrice($current, NULL, $issues);
  }

  /**
   * Resolves one price field anonymously, probing when enabled.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param string $field_name
   *   The price field.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Warnings, appended to.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\PriceGuardException
   *   When no resolver could produce the price (price_unavailable).
   */
  protected function resolveField(ProductVariationInterface $variation, MerchantFeedInterface $feed, StoreInterface $store, string $field_name, array &$issues): ?Price {
    $context = $this->context($store, ['field_name' => $field_name, self::CONTEXT_KEY => $feed->id()]);
    try {
      $price = $this->resolveAs(new AnonymousUserSession(), $variation, $context);
    }
    catch (\Throwable $e) {
      // An ERP timeout and the like: leave the item out this time and keep
      // its Merchant Center copy (PushPolicy::KEEP_CODES).
      throw new PriceGuardException('price_unavailable', new TranslatableMarkup('A price resolver failed with @class, so the price is unknown this time.', ['@class' => get_class($e)]), $e);
    }
    if ($price === NULL || !$feed->isPriceProbeEnabled()) {
      return $price;
    }

    $probe = new UserSession([
      'uid' => self::PROBE_UID,
      'name' => 'commerce_merchant_feed_probe',
      'roles' => [AccountInterface::AUTHENTICATED_ROLE],
    ]);
    try {
      $probe_price = $this->resolveAs($probe, $variation, $context);
    }
    catch (\Throwable $e) {
      $issues[] = Issue::warning('price_probe_failed', 'price', new TranslatableMarkup('A price resolver failed with @class when the current user was a logged-in account although the Context named an anonymous customer, so it reads the current user. The anonymous price was published.', ['@class' => get_class($e)]));
      return $price;
    }
    if ($probe_price === NULL || $probe_price->getCurrencyCode() !== $price->getCurrencyCode() || !$probe_price->equals($price)) {
      $issues[] = Issue::warning('price_reads_current_user', 'price', new TranslatableMarkup('The price changed when the current user was a logged-in account although the Context named an anonymous customer: a price resolver reads the current user instead of the Context. The anonymous price was published.'));
    }
    return $price;
  }

  /**
   * Builds the anonymous storefront Context.
   *
   * On Commerce 4 the storefront builds contexts through
   * commerce_store.current_context, which dispatches ContextCreateEvent so
   * modules can add data; the feed takes the same path (the current user is
   * the anonymous one while items are built). Commerce 3 has no such event.
   *
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param array<string, mixed> $data
   *   The context data.
   */
  protected function context(StoreInterface $store, array $data): Context {
    if (is_object($this->currentContext) && method_exists($this->currentContext, 'getContext')) {
      $this->accountSwitcher->switchTo(new AnonymousUserSession());
      try {
        $context = $this->currentContext->getContext($store, $data);
      }
      finally {
        $this->accountSwitcher->switchBack();
      }
      if ($context instanceof Context && $context->getCustomer()->isAnonymous()) {
        return $context;
      }
    }
    return new Context(new AnonymousUserSession(), $store, $this->time->getRequestTime(), $data);
  }

  /**
   * Returns the calculated price with the given adjustments, anonymously.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param list<string> $types
   *   The adjustment types, such as "promotion".
   */
  protected function calculate(ProductVariationInterface $variation, MerchantFeedInterface $feed, StoreInterface $store, array $types): ?Price {
    if ($this->priceCalculator === NULL) {
      return NULL;
    }
    $context = $this->context($store, ['field_name' => 'price', self::CONTEXT_KEY => $feed->id()]);
    $this->accountSwitcher->switchTo(new AnonymousUserSession());
    try {
      $calculated = $this->priceCalculator->calculate($variation, '1', $context, $types)->getCalculatedPrice();
    }
    catch (\Throwable) {
      // Without the promotion the resolved price still stands.
      return NULL;
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
    return $this->rounder->round($calculated);
  }

  /**
   * Runs the resolver chain with the given account as current user.
   */
  protected function resolveAs(AccountInterface $account, ProductVariationInterface $variation, Context $context): ?Price {
    $this->accountSwitcher->switchTo($account);
    try {
      $price = $this->chainPriceResolver->resolve($variation, '1', $context);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
    return $price instanceof Price ? $price : NULL;
  }

  /**
   * Refuses prices Google cannot take or the feed does not cover.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\PriceGuardException
   */
  protected function assertPublishable(Price $price, MerchantFeedInterface $feed): void {
    if ($price->getCurrencyCode() !== $feed->getCurrencyCode()) {
      throw new PriceGuardException('price_currency', new TranslatableMarkup('The price is in @actual but the feed publishes @expected. Prices are never converted.', [
        '@actual' => $price->getCurrencyCode(),
        '@expected' => $feed->getCurrencyCode(),
      ]));
    }
    if (!$price->isPositive()) {
      throw new PriceGuardException('price_not_positive', new TranslatableMarkup('The price is @price; Google does not accept zero or negative prices.', [
        '@price' => $price->getNumber(),
      ]));
    }
  }

}

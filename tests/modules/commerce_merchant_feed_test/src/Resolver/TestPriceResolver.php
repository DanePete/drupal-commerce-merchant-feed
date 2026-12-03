<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test\Resolver;

use Drupal\commerce\Context;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Resolver\PriceResolverInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Price resolvers of the kinds the price guard must tell apart.
 *
 * The mode in state picks the behavior. A "dealer" gets a dollar off.
 * - "leaky": the dealer is whoever is logged in, read from the current user
 *   instead of the Context (the probe's warning catches it).
 * - "context": the dealer is a logged-in customer named by the Context
 *   (correct per-customer pricing; anonymous gets the list price).
 * - "throw": throws when the current user is logged in.
 * - "session": the dealer is whoever's session says so.
 * - "cookie": the dealer is whoever sends a "dealer" cookie.
 * - "memo": like "context", but remembers the first price per variation for
 *   the rest of the process, whoever asks (an ERP resolver's memo).
 * - "fail_sku": throws a RuntimeException for the SKU in state FAIL_SKU.
 * - "error_sku": throws a TypeError for the SKU in state FAIL_SKU.
 * Anything else falls through to the next resolver.
 */
final class TestPriceResolver implements PriceResolverInterface {

  /**
   * The state key holding the mode.
   */
  public const STATE = 'commerce_merchant_feed_test.price_mode';

  /**
   * The state key holding the SKU that fails in the *_sku modes.
   */
  public const FAIL_SKU = 'commerce_merchant_feed_test.fail_sku';

  /**
   * Prices remembered in "memo" mode, by variation ID.
   *
   * @var array<int, \Drupal\commerce_price\Price>
   */
  protected array $memo = [];

  /**
   * Constructs the resolver.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    protected StateInterface $state,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolve(PurchasableEntityInterface $entity, $quantity, Context $context) {
    if ($context->getData('field_name', 'price') !== 'price') {
      return NULL;
    }
    $price = $entity->getPrice();
    if (!$price instanceof Price) {
      return NULL;
    }
    $dealer = $price->subtract(new Price('1', $price->getCurrencyCode()));
    $request = $this->requestStack->getCurrentRequest();
    $sku = $entity instanceof ProductVariationInterface ? $entity->getSku() : '';
    $fails = $this->state->get(self::FAIL_SKU) === $sku;
    return match ($this->state->get(self::STATE)) {
      'leaky' => $this->currentUser->isAuthenticated() ? $dealer : $price,
      'context' => $context->getCustomer()->isAuthenticated() ? $dealer : $price,
      'throw' => $this->currentUser->isAuthenticated() ? throw new \RuntimeException('Customer price service unavailable.') : $price,
      'session' => $request && $request->hasSession() && $request->getSession()->get('dealer') ? $dealer : $price,
      'cookie' => $request && $request->cookies->get('dealer') ? $dealer : $price,
      'memo' => $this->memo[(int) $entity->id()] ??= ($context->getCustomer()->isAuthenticated() ? $dealer : $price),
      'fail_sku' => $fails ? throw new \RuntimeException('ERP timeout for SKU ' . $sku) : $price,
      'error_sku' => $fails ? throw new \TypeError('Unexpected null from the ERP client.') : $price,
      'fail_all' => throw new \RuntimeException('ERP unavailable.'),
      default => NULL,
    };
  }

}

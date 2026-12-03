<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test\Hook;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Plays a module that hides some variations from some visitors.
 *
 * Wholesale-only or members-only variations are often hidden this way: the
 * product stays visible, one of its variations does not.
 */
final class TestAccessHooks {

  /**
   * State key: SKUs anonymous visitors may not view.
   */
  public const HIDDEN = 'commerce_merchant_feed_test.hidden';

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(protected StateInterface $state) {}

  /**
   * Implements hook_ENTITY_TYPE_access() for commerce_product_variation.
   */
  #[Hook('commerce_product_variation_access')]
  public function variationAccess(ProductVariationInterface $variation, string $operation, AccountInterface $account): AccessResultInterface {
    $hidden = in_array($variation->getSku(), (array) $this->state->get(self::HIDDEN, []), TRUE);
    return AccessResult::forbiddenIf($operation === 'view' && $hidden && $account->isAnonymous())->setCacheMaxAge(0);
  }

}

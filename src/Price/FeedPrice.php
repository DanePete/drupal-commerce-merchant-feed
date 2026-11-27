<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Price;

use Drupal\commerce_price\Price;

/**
 * The guarded prices for one variation.
 */
final class FeedPrice {

  /**
   * Constructs the prices.
   *
   * @param \Drupal\commerce_price\Price $price
   *   The regular price, rounded to the currency's fraction digits.
   * @param \Drupal\commerce_price\Price|null $salePrice
   *   The sale price, lower than the regular price, or NULL.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Warnings about how the price was resolved.
   */
  public function __construct(
    public readonly Price $price,
    public readonly ?Price $salePrice = NULL,
    public readonly array $issues = [],
  ) {}

}

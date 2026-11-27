<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\commerce_price\Price;

/**
 * One product variation, normalized into feed attributes.
 *
 * Values are keyed by Google attribute name. Their PHP shape depends on the
 * attribute kind: strings for text, a list of strings for additional images,
 * booleans for flags, an int timestamp for dates, a value/unit array for
 * weights, ints for handling times and a list of rate arrays for "shipping".
 *
 * Prices are held apart from the other values and can be set only once, by
 * the item builder, from the guarded price resolution. Event subscribers that
 * alter items can change anything else but never the price: that is the hard
 * guard against syndicating a customer-specific price.
 */
final class FeedItem {

  /**
   * Attribute values, keyed by attribute name.
   *
   * @var array<string, mixed>
   */
  private array $values = [];

  /**
   * The regular price.
   */
  private ?Price $price = NULL;

  /**
   * The sale price, when lower than the regular price.
   */
  private ?Price $salePrice = NULL;

  /**
   * Whether the prices have been set.
   */
  private bool $pricesLocked = FALSE;

  /**
   * Selected variant options for formats that describe them, label => value.
   *
   * @var array<string, string>
   */
  private array $variantOptions = [];

  /**
   * Constructs a feed item.
   *
   * @param int $variationId
   *   The product variation ID.
   * @param int $productId
   *   The parent product ID.
   * @param string $sku
   *   The variation SKU.
   * @param string $langcode
   *   The content language the item was built in.
   */
  public function __construct(
    public readonly int $variationId,
    public readonly int $productId,
    public readonly string $sku,
    public readonly string $langcode,
  ) {}

  /**
   * Returns one attribute value, or NULL when unset.
   */
  public function get(string $name): mixed {
    if ($name === 'price') {
      return $this->price;
    }
    if ($name === 'sale_price') {
      return $this->salePrice;
    }
    return $this->values[$name] ?? NULL;
  }

  /**
   * Whether the attribute has a non-empty value.
   */
  public function has(string $name): bool {
    $value = $this->get($name);
    return $value !== NULL && $value !== '' && $value !== [];
  }

  /**
   * Sets one attribute value.
   *
   * @throws \LogicException
   *   When asked to set a price; prices come only from the guarded resolver.
   */
  public function set(string $name, mixed $value): self {
    if ($name === 'price' || $name === 'sale_price') {
      throw new \LogicException('Feed item prices come only from the guarded price resolver and cannot be set as attributes.');
    }
    if ($value === NULL || $value === '' || $value === []) {
      unset($this->values[$name]);
    }
    else {
      $this->values[$name] = $value;
    }
    return $this;
  }

  /**
   * Removes one attribute value.
   *
   * @throws \LogicException
   *   When asked to remove a price.
   */
  public function remove(string $name): self {
    return $this->set($name, NULL);
  }

  /**
   * Returns every non-price value, keyed by attribute name.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function getValues(): array {
    return $this->values;
  }

  /**
   * Sets the prices. Callable once.
   *
   * @param \Drupal\commerce_price\Price $price
   *   The regular price.
   * @param \Drupal\commerce_price\Price|null $sale_price
   *   The sale price, if any.
   *
   * @throws \LogicException
   *   When the prices were already set.
   *
   * @internal
   *   Only the item builder calls this, after the price guard has run.
   */
  public function setPrices(Price $price, ?Price $sale_price = NULL): void {
    if ($this->pricesLocked) {
      throw new \LogicException('Feed item prices are already set and cannot be changed.');
    }
    $this->price = $price;
    $this->salePrice = $sale_price;
    $this->pricesLocked = TRUE;
  }

  /**
   * Returns the regular price.
   */
  public function getPrice(): ?Price {
    return $this->price;
  }

  /**
   * Returns the sale price.
   */
  public function getSalePrice(): ?Price {
    return $this->salePrice;
  }

  /**
   * Returns the selected variant options, label => value.
   *
   * @return array<string, string>
   *   The options.
   */
  public function getVariantOptions(): array {
    return $this->variantOptions;
  }

  /**
   * Sets the selected variant options, label => value.
   *
   * @param array<string, string> $options
   *   The options.
   */
  public function setVariantOptions(array $options): self {
    $this->variantOptions = $options;
    return $this;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

/**
 * The outcome of building one variation: an item, issues, or both.
 */
final class BuildResult {

  /**
   * Constructs a build result.
   *
   * @param int $variationId
   *   The variation ID.
   * @param int $productId
   *   The product ID, 0 when the variation has none.
   * @param string $sku
   *   The variation SKU.
   * @param \Drupal\commerce_merchant_feed\Feed\FeedItem|null $item
   *   The item, or NULL when it is excluded.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Every issue found, errors and warnings.
   */
  public function __construct(
    public readonly int $variationId,
    public readonly int $productId,
    public readonly string $sku,
    public readonly ?FeedItem $item,
    public readonly array $issues,
  ) {}

  /**
   * Whether the item goes into the feed.
   */
  public function isIncluded(): bool {
    return $this->item !== NULL;
  }

  /**
   * Returns a copy with more issues.
   *
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   The issues to add.
   */
  public function withIssues(array $issues): self {
    return new self($this->variationId, $this->productId, $this->sku, $this->item, array_merge($this->issues, $issues));
  }

  /**
   * Counts the issues of one severity.
   */
  public function count(IssueSeverity $severity): int {
    return count(array_filter($this->issues, static fn (Issue $issue): bool => $issue->severity === $severity));
  }

}

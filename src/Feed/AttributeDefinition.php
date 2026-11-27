<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Describes one product data attribute and the limits Google sets on it.
 *
 * Limits come from the Merchant Center product data specification
 * (support.google.com/merchants/answer/7052112).
 */
final class AttributeDefinition {

  /**
   * Constructs an attribute definition.
   *
   * @param string $name
   *   The attribute name as Google spells it in feeds, e.g. "image_link".
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The administrative label.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeKind $kind
   *   The value shape.
   * @param int|null $maxLength
   *   The maximum length in characters of one value, if Google sets one.
   * @param int $maxValues
   *   How many values the attribute accepts.
   * @param bool $required
   *   Whether every item needs a value.
   * @param string[] $allowedValues
   *   For enum attributes, the accepted lower-case keywords.
   * @param array<string, \Drupal\Core\StringTranslation\TranslatableMarkup> $computedSources
   *   Sources the module computes itself, keyed by source ID.
   * @param string|null $defaultSource
   *   The source a new feed starts with.
   * @param bool $truncate
   *   TRUE to shorten an over-long value with a warning, FALSE to drop it.
   * @param bool $mappable
   *   Whether site fields and fixed values may feed the attribute.
   * @param bool $hierarchical
   *   Whether taxonomy references render as a "Parent > Child" path.
   */
  public function __construct(
    public readonly string $name,
    public readonly TranslatableMarkup $label,
    public readonly AttributeKind $kind,
    public readonly ?int $maxLength = NULL,
    public readonly int $maxValues = 1,
    public readonly bool $required = FALSE,
    public readonly array $allowedValues = [],
    public readonly array $computedSources = [],
    public readonly ?string $defaultSource = NULL,
    public readonly bool $truncate = TRUE,
    public readonly bool $mappable = TRUE,
    public readonly bool $hierarchical = FALSE,
  ) {}

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

/**
 * The value shapes a feed attribute can hold.
 *
 * The kind decides which Drupal fields can feed an attribute and how a raw
 * field value is normalized before validation.
 */
enum AttributeKind: string {

  // Plain text: HTML is stripped and whitespace collapsed.
  case Text = 'text';

  // One of a fixed list of lower-case keywords (condition, gender...).
  case Enum = 'enum';

  // An absolute image URL from an image, file or media reference field.
  case Image = 'image';

  // Up to ten absolute image URLs.
  case Images = 'images';

  // A yes/no flag.
  case Boolean = 'boolean';

  // A weight: number plus one of lb, oz, g or kg.
  case Weight = 'weight';

  // A point in time, stored as a Unix timestamp.
  case Date = 'date';

  // A GTIN, validated by length and check digit.
  case Gtin = 'gtin';

  // Values the module computes itself (link, price, availability...).
  case Computed = 'computed';

}

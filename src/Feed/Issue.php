<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A problem found while building one feed item.
 */
final class Issue {

  /**
   * Constructs an issue.
   *
   * @param \Drupal\commerce_merchant_feed\Feed\IssueSeverity $severity
   *   Whether the item was excluded (error) or only degraded (warning).
   * @param string $code
   *   A stable machine code, e.g. "missing_required", for filtering.
   * @param string $attribute
   *   The attribute concerned, or an empty string for the whole item.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   The message. It is stored untranslated with its arguments so the report
   *   can show it in the reader's language.
   */
  public function __construct(
    public readonly IssueSeverity $severity,
    public readonly string $code,
    public readonly string $attribute,
    public readonly TranslatableMarkup $message,
  ) {}

  /**
   * Creates an error.
   */
  public static function error(string $code, string $attribute, TranslatableMarkup $message): self {
    return new self(IssueSeverity::Error, $code, $attribute, $message);
  }

  /**
   * Creates a warning.
   */
  public static function warning(string $code, string $attribute, TranslatableMarkup $message): self {
    return new self(IssueSeverity::Warning, $code, $attribute, $message);
  }

}

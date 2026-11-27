<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Exception;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Thrown when a variation's price must not be syndicated.
 */
final class PriceGuardException extends \RuntimeException {

  /**
   * Constructs the exception.
   *
   * @param string $issueCode
   *   The issue code recorded in the validation report.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $reason
   *   The reason, for the report.
   * @param \Throwable|null $previous
   *   The exception a resolver threw, if any.
   */
  public function __construct(
    public readonly string $issueCode,
    public readonly TranslatableMarkup $reason,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($reason->getUntranslatedString(), 0, $previous);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Ui;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Wraps a wide table so it scrolls in its own box, not the whole page.
 *
 * The box is a labelled, focusable region so keyboard users can scroll it
 * (WCAG 2.1.1) and screen readers announce what it holds.
 */
final class ScrollableTable {

  /**
   * Wraps a table render array.
   *
   * @param array<string, mixed> $table
   *   The table.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $label
   *   The region's accessible name, usually the table caption.
   *
   * @return array<string, mixed>
   *   A container holding the table.
   */
  public static function wrap(array $table, TranslatableMarkup|string $label): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['commerce-merchant-feed-scroll'],
        'role' => 'region',
        'aria-label' => (string) $label,
        'tabindex' => '0',
      ],
      '#attached' => ['library' => ['commerce_merchant_feed/admin']],
      'table' => $table,
    ];
  }

}

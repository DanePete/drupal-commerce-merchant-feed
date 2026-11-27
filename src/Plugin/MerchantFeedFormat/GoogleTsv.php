<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat;

use Drupal\commerce_merchant_feed\Attribute\MerchantFeedFormat;
use Drupal\commerce_merchant_feed\Feed\FeedContext;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatBase;
use Drupal\commerce_price\Price;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Google Merchant Center tab-delimited text feed.
 *
 * The first row names the attributes. Cells never contain tabs or line
 * breaks, lists are comma-separated with commas inside URLs encoded as %2C,
 * and sub-attributes use the "shipping(country:service:price)" header form.
 *
 * @see https://support.google.com/merchants/answer/160567
 * @see https://support.google.com/merchants/answer/6324484
 */
#[MerchantFeedFormat(
  id: 'google_tsv',
  label: new TranslatableMarkup('Google Merchant Center TSV'),
  description: new TranslatableMarkup('Tab-separated text, for Merchant Center or a spreadsheet.'),
  filename: 'google.tsv',
  mimeType: 'text/tab-separated-values; charset=utf-8',
)]
final class GoogleTsv extends FeedFormatBase {

  /**
   * {@inheritdoc}
   */
  public function header(FeedContext $context): string {
    $names = [];
    foreach ($context->columns as $column) {
      $names[] = match ($column) {
        'shipping' => 'shipping(' . implode(':', $context->shippingFields) . ')',
        'native_commerce' => 'native_commerce(checkout_eligibility)',
        default => $column,
      };
    }
    return implode("\t", $names) . "\n";
  }

  /**
   * {@inheritdoc}
   */
  public function item(FeedItem $item, FeedContext $context): string {
    $cells = [];
    foreach ($context->columns as $column) {
      $cells[] = $this->cell($column, $item->get($column), $context);
    }
    return implode("\t", $cells) . "\n";
  }

  /**
   * {@inheritdoc}
   */
  public function footer(FeedContext $context): string {
    return '';
  }

  /**
   * Formats one cell.
   */
  private function cell(string $column, mixed $value, FeedContext $context): string {
    if ($value === NULL || $value === '' || $value === []) {
      return '';
    }
    $text = match (TRUE) {
      $column === 'shipping' && is_array($value) => $this->shippingCell($value, $context),
      $column === 'native_commerce' => $value ? 'true' : 'false',
      $value instanceof Price => $this->money($value),
      is_bool($value) => $this->yesNo($value),
      $column === 'availability_date' && is_int($value) => $this->date($value),
      is_array($value) && isset($value['value'], $value['unit']) => $this->weight($value),
      is_array($value) => implode(',', array_map(static fn ($single): string => str_replace(',', '%2C', (string) $single), $value)),
      default => (string) $value,
    };
    return $this->clean($text);
  }

  /**
   * Formats the shipping rates; several rates are comma-separated.
   *
   * @param array<int, array<string, mixed>> $rates
   *   The rates.
   * @param \Drupal\commerce_merchant_feed\Feed\FeedContext $context
   *   The feed context, naming the sub-attributes in column order.
   */
  private function shippingCell(array $rates, FeedContext $context): string {
    $groups = [];
    foreach ($rates as $rate) {
      $values = $this->shippingValues($rate);
      $parts = [];
      foreach ($context->shippingFields as $field) {
        // Colons separate sub-attributes, so they cannot appear in a value.
        $parts[] = str_replace([':', ','], ' ', $values[$field] ?? '');
      }
      $groups[] = implode(':', $parts);
    }
    return implode(',', $groups);
  }

  /**
   * Removes characters that would break the row structure.
   *
   * A value starting with a double quote would be read by quote-aware
   * parsers, Google's among them, as the start of a quoted field, so such
   * a cell is quoted with its quotes doubled.
   */
  private function clean(string $text): string {
    $text = trim((string) preg_replace('/[\t\r\n]+/', ' ', self::sanitize($text)));
    if (str_starts_with($text, '"')) {
      $text = '"' . str_replace('"', '""', $text) . '"';
    }
    return $text;
  }

}

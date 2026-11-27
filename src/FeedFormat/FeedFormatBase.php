<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\FeedFormat;

use Drupal\commerce_price\Calculator;
use Drupal\commerce_price\Price;
use Drupal\Core\Plugin\PluginBase;

/**
 * Shared value formatting for feed formats.
 */
abstract class FeedFormatBase extends PluginBase implements FeedFormatInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) $this->pluginDefinition['label'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFilename(): string {
    return (string) $this->pluginDefinition['filename'];
  }

  /**
   * {@inheritdoc}
   */
  public function getMimeType(): string {
    return (string) $this->pluginDefinition['mimeType'];
  }

  /**
   * {@inheritdoc}
   */
  public function requiredAttributes(): array {
    return [];
  }

  /**
   * Formats a price as Google and OpenAI write money: "15.00 USD".
   *
   * The builder has already rounded the number to the currency's fraction
   * digits. Google takes at most two decimals and rounds any more itself
   * (product data specification, price), so currencies with three (KWD,
   * BHD, OMR...) are rounded here, half up, to say exactly what Google will
   * show. The Merchant API's micros keep the full precision.
   */
  protected function money(Price $price): string {
    $number = $price->getNumber();
    $decimals = strlen((string) strrchr($number, '.')) - 1;
    if ($decimals > 2) {
      $number = Calculator::round($number, 2);
    }
    return $number . ' ' . $price->getCurrencyCode();
  }

  /**
   * Makes a string safe for any feed file.
   *
   * Invalid UTF-8 is replaced and control characters XML 1.0 forbids (and
   * the two Unicode non-characters) are removed. One such character from a
   * subscriber's attribute would otherwise make the whole XML file
   * unreadable, and Google rejects the file, not the item.
   */
  public static function sanitize(string $text): string {
    $text = mb_scrub($text, 'UTF-8');
    // cspell:ignore FFFE
    return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u', '', $text);
  }

  /**
   * Formats a timestamp as ISO 8601 with minutes, in UTC: "2026-12-01T09:30Z".
   */
  protected function date(int $timestamp): string {
    return gmdate('Y-m-d\TH:i', $timestamp) . 'Z';
  }

  /**
   * Formats a weight value array as "1.5 kg".
   *
   * @param array{value: string, unit: string} $weight
   *   The weight.
   */
  protected function weight(array $weight): string {
    return $weight['value'] . ' ' . $weight['unit'];
  }

  /**
   * Formats a flag the way Google's feed attributes spell it.
   */
  protected function yesNo(bool $value): string {
    return $value ? 'yes' : 'no';
  }

  /**
   * Returns one shipping rate's sub-attribute values, keyed by name.
   *
   * Only sub-attributes with a value are returned, as strings.
   *
   * @param array<string, mixed> $rate
   *   The rate: country, service, price (Price|null) and handling and transit
   *   bounds (int|null).
   *
   * @return array<string, string>
   *   The values.
   */
  protected function shippingValues(array $rate): array {
    $values = [];
    foreach ($rate as $name => $value) {
      if ($value === NULL || $value === '') {
        continue;
      }
      $values[$name] = $value instanceof Price ? $this->money($value) : (string) $value;
    }
    return $values;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat;

use Drupal\commerce_merchant_feed\Attribute\MerchantFeedFormat;
use Drupal\commerce_merchant_feed\Feed\AttributeRegistry;
use Drupal\commerce_merchant_feed\Feed\FeedContext;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatBase;
use Drupal\commerce_price\Price;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Google Merchant Center RSS 2.0 feed with the g: namespace.
 *
 * @see https://support.google.com/merchants/answer/160589
 */
#[MerchantFeedFormat(
  id: 'google_xml',
  label: new TranslatableMarkup('Google Merchant Center XML (RSS 2.0)'),
  description: new TranslatableMarkup('For a Merchant Center scheduled fetch.'),
  filename: 'google.xml',
  mimeType: 'application/xml; charset=utf-8',
)]
final class GoogleXml extends FeedFormatBase {

  /**
   * The Google product data namespace.
   */
  public const NAMESPACE_URI = 'http://base.google.com/ns/1.0';

  /**
   * {@inheritdoc}
   */
  public function header(FeedContext $context): string {
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
      . '<rss version="2.0" xmlns:g="' . self::NAMESPACE_URI . '">' . "\n"
      . "<channel>\n"
      . '<title>' . $this->escape($context->title) . "</title>\n"
      . '<link>' . $this->escape($context->siteUrl) . "</link>\n"
      . '<description>' . $this->escape($context->description !== '' ? $context->description : $context->title) . "</description>\n";
  }

  /**
   * {@inheritdoc}
   */
  public function item(FeedItem $item, FeedContext $context): string {
    $writer = new \XMLWriter();
    $writer->openMemory();
    $writer->setIndent(TRUE);
    $writer->setIndentString('  ');
    $writer->startElement('item');
    foreach ($this->orderedValues($item) as $name => $value) {
      $this->writeAttribute($writer, $name, $value);
    }
    $writer->endElement();
    return $writer->outputMemory();
  }

  /**
   * {@inheritdoc}
   */
  public function footer(FeedContext $context): string {
    return "</channel>\n</rss>\n";
  }

  /**
   * Returns the item's values, registry attributes first, then any others.
   *
   * @return array<string, mixed>
   *   The values keyed by attribute name.
   */
  private function orderedValues(FeedItem $item): array {
    $values = $item->getValues();
    $ordered = [];
    foreach (array_keys(AttributeRegistry::all()) as $name) {
      if ($item->has($name)) {
        $ordered[$name] = $item->get($name);
      }
      unset($values[$name]);
    }
    // Attributes added by event subscribers that the registry does not know.
    ksort($values);
    foreach ($values as $name => $value) {
      if (preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
        $ordered[$name] = $value;
      }
    }
    return $ordered;
  }

  /**
   * Writes one attribute, repeating the element for list values.
   */
  private function writeAttribute(\XMLWriter $writer, string $name, mixed $value): void {
    if ($name === 'shipping' && is_array($value)) {
      foreach ($value as $rate) {
        $writer->startElement('g:shipping');
        foreach ($this->shippingValues($rate) as $sub_name => $sub_value) {
          $writer->writeElement('g:' . $sub_name, self::sanitize($sub_value));
        }
        $writer->endElement();
      }
      return;
    }
    if ($name === 'native_commerce') {
      $writer->startElement('g:native_commerce');
      $writer->writeElement('g:checkout_eligibility', $value ? 'true' : 'false');
      $writer->endElement();
      return;
    }
    if (is_array($value) && array_is_list($value)) {
      foreach ($value as $single) {
        $writer->writeElement('g:' . $name, $this->scalar($single));
      }
      return;
    }
    $writer->writeElement('g:' . $name, $this->scalar($value, $name));
  }

  /**
   * Converts one value to its feed text.
   */
  private function scalar(mixed $value, string $name = ''): string {
    return self::sanitize(match (TRUE) {
      $value instanceof Price => $this->money($value),
      is_bool($value) => $this->yesNo($value),
      $name === 'availability_date' && is_int($value) => $this->date($value),
      is_array($value) && isset($value['value'], $value['unit']) => $this->weight($value),
      is_scalar($value) || $value instanceof \Stringable => (string) $value,
      default => '',
    });
  }

  /**
   * Escapes text for an XML element body.
   */
  private function escape(string $text): string {
    return htmlspecialchars(self::sanitize($text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

}

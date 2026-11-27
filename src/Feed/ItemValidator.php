<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Normalizes a built item to Google's limits and reports what it changed.
 *
 * Runs after the item alter event, so values set by subscribers are held to
 * the same rules as values read from fields. A value that breaks a limit is
 * shortened (titles, descriptions...) or dropped (identifiers, URLs, enums)
 * with a warning; a missing required value is an error, and an item with any
 * error is left out of the feed.
 */
final class ItemValidator {

  /**
   * GTIN prefixes Google refuses: restricted circulation and coupons.
   *
   * Checked against the GTIN-13 form (GTIN-12 and GTIN-8 left-padded).
   */
  private const GTIN_RESTRICTED_PREFIXES = ['02', '04', '2', '05', '98', '99'];

  /**
   * Weight limits per unit, from the shipping_weight specification.
   */
  private const WEIGHT_LIMITS = ['lb' => 2000, 'oz' => 32000, 'g' => 1000000, 'kg' => 1000];

  /**
   * The attributes that tell variants of one item group apart.
   */
  public const VARIANT_ATTRIBUTES = ['color', 'size', 'material', 'pattern', 'gender', 'age_group'];

  /**
   * Image file extensions Google accepts: JPEG, WebP, PNG, GIF, BMP, TIFF.
   *
   * From the product data specification's image_link page.
   */
  public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'webp', 'png', 'gif', 'bmp', 'tif', 'tiff'];

  /**
   * Image file extensions Google does not accept, which are dropped.
   */
  public const UNSUPPORTED_IMAGE_EXTENSIONS = ['svg', 'svgz', 'avif', 'heic', 'heif', 'ico', 'jxl'];

  /**
   * The longest value of an attribute added by a subscriber.
   */
  public const CUSTOM_MAX_LENGTH = 1000;

  /**
   * Validates and normalizes an item in place.
   *
   * @param \Drupal\commerce_merchant_feed\Feed\FeedItem $item
   *   The item.
   * @param bool $auto_identifier_exists
   *   Whether to set identifier_exists to "no" when the item ends up with
   *   neither GTIN nor MPN.
   * @param int $now
   *   The current time, for date sanity checks.
   *
   * @return list<\Drupal\commerce_merchant_feed\Feed\Issue>
   *   The issues found.
   */
  public function validate(FeedItem $item, bool $auto_identifier_exists, int $now): array {
    $issues = [];
    foreach (AttributeRegistry::all() as $name => $definition) {
      if (!$item->has($name) || in_array($name, ['price', 'sale_price'], TRUE)) {
        continue;
      }
      $value = $item->get($name);
      $normalized = match ($definition->kind) {
        AttributeKind::Text => $this->text($value, $definition, $issues),
        AttributeKind::Enum => $this->enum($value, $definition, $issues),
        AttributeKind::Image => $this->url($value, $definition, $issues),
        AttributeKind::Images => $this->urls($value, $definition, $issues),
        AttributeKind::Gtin => $this->gtin($value, $issues),
        AttributeKind::Weight => $this->weight($value, $definition, $issues),
        AttributeKind::Date => $this->date($value, $definition, $now, $issues),
        AttributeKind::Boolean => is_bool($value) ? $value : $this->dropped($definition, $issues),
        AttributeKind::Computed => $this->computed($name, $value, $definition, $issues),
      };
      $item->set($name, $normalized);
    }
    $this->customAttributes($item, $issues);

    if ($auto_identifier_exists && !$item->has('gtin') && !$item->has('mpn')) {
      $item->set('identifier_exists', FALSE);
    }
    if ($item->get('identifier_exists') === FALSE && $item->has('gtin')) {
      $issues[] = Issue::warning('identifier_conflict', 'identifier_exists', new TranslatableMarkup('identifier_exists is "no" but the item has a GTIN, so identifier_exists was left out.'));
      $item->remove('identifier_exists');
    }

    // Required attributes.
    foreach (['id', 'title', 'description', 'link', 'image_link', 'availability'] as $name) {
      if (!$item->has($name)) {
        $issues[] = Issue::error($name === 'image_link' ? 'missing_image' : 'missing_required', $name, new TranslatableMarkup('The required attribute @attribute has no value.', ['@attribute' => $name]));
      }
    }
    if (!$item->getPrice()) {
      $issues[] = Issue::error('missing_required', 'price', new TranslatableMarkup('The required attribute @attribute has no value.', ['@attribute' => 'price']));
    }
    if (!$item->has('brand') && $item->get('identifier_exists') !== FALSE) {
      $issues[] = Issue::error('missing_brand', 'brand', new TranslatableMarkup('Google requires a brand for new products. Map a brand, or set identifier_exists to "no" for products without brand, GTIN and MPN.'));
    }
    $availability = $item->get('availability');
    if ($availability === 'preorder' && !$item->has('availability_date')) {
      $issues[] = Issue::error('missing_availability_date', 'availability_date', new TranslatableMarkup('Preorder items need an availability date.'));
    }
    elseif ($availability === 'backorder' && !$item->has('availability_date')) {
      $issues[] = Issue::warning('missing_availability_date', 'availability_date', new TranslatableMarkup('Backorder items should have an availability date.'));
    }
    if (!$item->has('gtin') && !$item->has('mpn') && $item->get('identifier_exists') !== FALSE) {
      $issues[] = Issue::warning('missing_identifiers', 'gtin', new TranslatableMarkup('The item has neither GTIN nor MPN; Google may limit how it is shown.'));
    }
    if ($item->has('item_group_id') && !array_filter(self::VARIANT_ATTRIBUTES, $item->has(...))) {
      $issues[] = Issue::warning('missing_variant_attribute', 'item_group_id', new TranslatableMarkup('The item is a variant (it has an item group) but none of color, size, material, pattern, gender or age group, so Google cannot tell the variants apart. Map the variation attribute that differs.'));
    }

    return $issues;
  }

  /**
   * Cleans attributes the registry does not know, added by subscribers.
   *
   * They go to the XML and the API as they are, so they must be plain text
   * or a list of it, within a length Google accepts.
   *
   * @param \Drupal\commerce_merchant_feed\Feed\FeedItem $item
   *   The item.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function customAttributes(FeedItem $item, array &$issues): void {
    $known = AttributeRegistry::all();
    foreach ($item->getValues() as $name => $value) {
      if (isset($known[$name])) {
        continue;
      }
      $clean = [];
      $valid = TRUE;
      foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $single) {
        if (!is_scalar($single) && !$single instanceof \Stringable) {
          $valid = FALSE;
          break;
        }
        $text = is_bool($single) ? ($single ? 'true' : 'false') : self::plainText((string) $single);
        if ($text === '' || mb_strlen($text) > self::CUSTOM_MAX_LENGTH) {
          $valid = FALSE;
          break;
        }
        $clean[] = $text;
      }
      if (!$valid || !$clean) {
        $issues[] = Issue::warning('invalid_custom_attribute', (string) $name, new TranslatableMarkup('The attribute @attribute added by a module is not plain text of 1 to @max characters and was left out.', [
          '@attribute' => $name,
          '@max' => self::CUSTOM_MAX_LENGTH,
        ]));
        $item->remove((string) $name);
        continue;
      }
      $item->set((string) $name, is_array($value) ? $clean : $clean[0]);
    }
  }

  /**
   * Converts HTML or plain text to clean single-line text within limits.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function text(mixed $value, AttributeDefinition $definition, array &$issues): ?string {
    if (is_array($value)) {
      $value = reset($value);
    }
    if (!is_scalar($value)) {
      return $this->dropped($definition, $issues);
    }
    $text = self::plainText((string) $value);
    if ($text === '') {
      return NULL;
    }
    if ($definition->maxLength !== NULL && mb_strlen($text) > $definition->maxLength) {
      if (!$definition->truncate) {
        $issues[] = Issue::warning('too_long', $definition->name, new TranslatableMarkup('@attribute is longer than @max characters and was left out.', [
          '@attribute' => $definition->name,
          '@max' => $definition->maxLength,
        ]));
        return NULL;
      }
      $issues[] = Issue::warning('truncated', $definition->name, new TranslatableMarkup('@attribute was shortened to @max characters.', [
        '@attribute' => $definition->name,
        '@max' => $definition->maxLength,
      ]));
      $text = self::truncate($text, $definition->maxLength);
    }
    return $text;
  }

  /**
   * Normalizes an enum keyword.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function enum(mixed $value, AttributeDefinition $definition, array &$issues): ?string {
    if (is_array($value)) {
      $value = reset($value);
    }
    $keyword = is_scalar($value) ? strtolower(trim((string) $value)) : '';
    if (in_array($keyword, $definition->allowedValues, TRUE)) {
      return $keyword;
    }
    $issues[] = Issue::warning('invalid_value', $definition->name, new TranslatableMarkup('"@value" is not a valid @attribute (expected one of: @allowed) and was left out.', [
      '@value' => is_scalar($value) ? (string) $value : '',
      '@attribute' => $definition->name,
      '@allowed' => implode(', ', $definition->allowedValues),
    ]));
    return NULL;
  }

  /**
   * Validates one absolute http(s) URL.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function url(mixed $value, AttributeDefinition $definition, array &$issues): ?string {
    if (is_array($value)) {
      $value = reset($value);
    }
    $url = is_string($value) ? self::cleanUrl($value) : NULL;
    if ($url === NULL) {
      $issues[] = Issue::warning('invalid_url', $definition->name, new TranslatableMarkup('@attribute is not an absolute http or https URL and was left out.', ['@attribute' => $definition->name]));
      return NULL;
    }
    if (mb_strlen($url) > ($definition->maxLength ?? 2000)) {
      $issues[] = Issue::warning('too_long', $definition->name, new TranslatableMarkup('@attribute is longer than @max characters and was left out.', [
        '@attribute' => $definition->name,
        '@max' => $definition->maxLength ?? 2000,
      ]));
      return NULL;
    }
    if (in_array($definition->kind, [AttributeKind::Image, AttributeKind::Images], TRUE)) {
      $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
      if (in_array($extension, self::UNSUPPORTED_IMAGE_EXTENSIONS, TRUE)) {
        $issues[] = Issue::warning('unsupported_image', $definition->name, new TranslatableMarkup('@attribute is a .@extension image, which Google does not accept (use JPEG, WebP, PNG, GIF, BMP or TIFF), and was left out.', [
          '@attribute' => $definition->name,
          '@extension' => $extension,
        ]));
        return NULL;
      }
      if (str_contains((string) parse_url($url, PHP_URL_PATH), '/system/files/')) {
        $issues[] = Issue::warning('private_image', $definition->name, new TranslatableMarkup('@attribute points at a private file, which Google cannot download without a login.', ['@attribute' => $definition->name]));
      }
    }
    return $url;
  }

  /**
   * Validates a list of URLs, capped at the attribute's value count.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   *
   * @return list<string>
   *   The valid URLs.
   */
  private function urls(mixed $value, AttributeDefinition $definition, array &$issues): array {
    $urls = [];
    foreach ((array) $value as $single) {
      $url = $this->url($single, $definition, $issues);
      if ($url !== NULL && !in_array($url, $urls, TRUE)) {
        $urls[] = $url;
      }
    }
    if (count($urls) > $definition->maxValues) {
      $issues[] = Issue::warning('too_many_values', $definition->name, new TranslatableMarkup('Only the first @max values of @attribute were kept.', [
        '@max' => $definition->maxValues,
        '@attribute' => $definition->name,
      ]));
      $urls = array_slice($urls, 0, $definition->maxValues);
    }
    return $urls;
  }

  /**
   * Validates a GTIN by length, check digit and prefix.
   *
   * @param mixed $value
   *   The raw value.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function gtin(mixed $value, array &$issues): ?string {
    if (is_array($value)) {
      $value = reset($value);
    }
    $raw = is_scalar($value) ? (string) $value : '';
    $reason = self::gtinProblem($raw);
    if ($reason === NULL) {
      return preg_replace('/[\s-]+/', '', $raw);
    }
    $issues[] = Issue::warning('invalid_gtin', 'gtin', new TranslatableMarkup('GTIN "@gtin" was left out: @reason', [
      '@gtin' => $raw,
      '@reason' => $reason,
    ]));
    return NULL;
  }

  /**
   * Explains what is wrong with a GTIN, or returns NULL when it is valid.
   *
   * Spaces and dashes are ignored, as Google ignores them.
   */
  public static function gtinProblem(string $gtin): ?TranslatableMarkup {
    $digits = (string) preg_replace('/[\s-]+/', '', $gtin);
    if (!preg_match('/^\d+$/', $digits)) {
      return new TranslatableMarkup('it may contain only digits.');
    }
    if (!in_array(strlen($digits), [8, 12, 13, 14], TRUE)) {
      return new TranslatableMarkup('it must have 8, 12, 13 or 14 digits.');
    }
    if (!self::gtinCheckDigitValid($digits)) {
      return new TranslatableMarkup('the check digit is wrong.');
    }
    if (strlen($digits) !== 8) {
      $gtin13 = strlen($digits) === 14 ? substr($digits, 1) : str_pad($digits, 13, '0', STR_PAD_LEFT);
      foreach (self::GTIN_RESTRICTED_PREFIXES as $prefix) {
        if (str_starts_with($gtin13, $prefix)) {
          return new TranslatableMarkup('the number is in a restricted or coupon range.');
        }
      }
    }
    return NULL;
  }

  /**
   * Checks the GS1 mod-10 check digit.
   */
  public static function gtinCheckDigitValid(string $digits): bool {
    $sum = 0;
    $length = strlen($digits);
    // From the digit left of the check digit, weights alternate 3, 1, 3...
    for ($i = $length - 2, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight) {
      $sum += (int) $digits[$i] * $weight;
    }
    return (10 - $sum % 10) % 10 === (int) $digits[$length - 1];
  }

  /**
   * Validates a weight.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   *
   * @return array{value: string, unit: string}|null
   *   The weight.
   */
  private function weight(mixed $value, AttributeDefinition $definition, array &$issues): ?array {
    if (is_array($value) && array_is_list($value)) {
      $value = reset($value);
    }
    if (!is_array($value) || !isset($value['value'], $value['unit']) || !is_numeric($value['value']) || !isset(self::WEIGHT_LIMITS[$value['unit']])) {
      return $this->dropped($definition, $issues);
    }
    $number = (float) $value['value'];
    if ($number <= 0 || $number > self::WEIGHT_LIMITS[$value['unit']]) {
      $issues[] = Issue::warning('out_of_range', $definition->name, new TranslatableMarkup('@attribute @value @unit is outside the range Google accepts and was left out.', [
        '@attribute' => $definition->name,
        '@value' => $value['value'],
        '@unit' => $value['unit'],
      ]));
      return NULL;
    }
    return ['value' => (string) $value['value'], 'unit' => (string) $value['unit']];
  }

  /**
   * Validates a date.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param int $now
   *   The current time.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function date(mixed $value, AttributeDefinition $definition, int $now, array &$issues): ?int {
    if (is_array($value)) {
      $value = reset($value);
    }
    if (is_string($value) && !is_numeric($value)) {
      $value = strtotime($value) ?: NULL;
    }
    if (!is_numeric($value)) {
      return $this->dropped($definition, $issues);
    }
    $timestamp = (int) $value;
    if ($definition->name === 'availability_date' && $timestamp > $now + 366 * 86400) {
      $issues[] = Issue::warning('date_too_far', $definition->name, new TranslatableMarkup('The availability date is more than a year ahead; Google accepts dates up to one year in the future.'));
    }
    return $timestamp;
  }

  /**
   * Validates values the module computes.
   *
   * @param string $name
   *   The attribute name.
   * @param mixed $value
   *   The value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function computed(string $name, mixed $value, AttributeDefinition $definition, array &$issues): mixed {
    return match ($name) {
      'id' => $this->identifier($value, $definition, $issues),
      'link' => $this->url($value, $definition, $issues),
      'availability' => in_array($value, $definition->allowedValues, TRUE) ? $value : NULL,
      'min_handling_time', 'max_handling_time' => is_int($value) && $value >= 0 ? $value : NULL,
      default => $value,
    };
  }

  /**
   * Validates the item ID, which can be neither shortened nor dropped.
   *
   * @param mixed $value
   *   The raw value.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function identifier(mixed $value, AttributeDefinition $definition, array &$issues): ?string {
    $id = is_scalar($value) ? trim(self::plainText((string) $value)) : '';
    if ($id === '' || mb_strlen($id) > ($definition->maxLength ?? 50)) {
      $issues[] = Issue::error('invalid_id', 'id', new TranslatableMarkup('The item ID "@id" is empty or longer than @max characters; IDs cannot be shortened because Google tracks the item by it.', [
        '@id' => is_scalar($value) ? (string) $value : '',
        '@max' => $definition->maxLength ?? 50,
      ]));
      return NULL;
    }
    return $id;
  }

  /**
   * Records a value of the wrong shape and drops it.
   *
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param list<\Drupal\commerce_merchant_feed\Feed\Issue> $issues
   *   Issues, appended to.
   */
  private function dropped(AttributeDefinition $definition, array &$issues): null {
    $issues[] = Issue::warning('invalid_value', $definition->name, new TranslatableMarkup('@attribute has a value of the wrong type and was left out.', ['@attribute' => $definition->name]));
    return NULL;
  }

  /**
   * Makes text single-line, valid UTF-8, without forbidden characters.
   *
   * Angle brackets and entities are kept: in plain text, "Ratio <2:1>" and
   * "&amp;" are what the editor typed. HTML is converted by htmlToText().
   */
  public static function plainText(string $value): string {
    $value = mb_scrub($value, 'UTF-8');
    // XML 1.0 forbids C0 controls other than tab, line feed and return.
    // cspell:ignore FFFE
    $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u', '', $value);
    return trim((string) preg_replace('/\s+/u', ' ', $value));
  }

  /**
   * Converts HTML, from a formatted text field, to plain text.
   */
  public static function htmlToText(string $value): string {
    $value = mb_scrub($value, 'UTF-8');
    $value = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $value);
    // Tags become spaces so "<p>a</p><p>b</p>" does not run together.
    $value = (string) preg_replace('/<[^>]*>/', ' ', $value);
    return self::plainText(Html::decodeEntities($value));
  }

  /**
   * Shortens text at a word boundary, ending with an ellipsis.
   */
  public static function truncate(string $text, int $max): string {
    if (mb_strlen($text) <= $max) {
      return $text;
    }
    $cut = mb_substr($text, 0, $max - 1);
    $space = mb_strrpos($cut, ' ');
    if ($space !== FALSE && $space > $max * 0.8) {
      $cut = mb_substr($cut, 0, $space);
    }
    return rtrim($cut, " ,.;:-") . '…';
  }

  /**
   * Returns a cleaned absolute http(s) URL, or NULL.
   */
  public static function cleanUrl(string $url): ?string {
    $url = str_replace(' ', '%20', trim($url));
    if (!preg_match('#^https?://[^/\s]+#i', $url) || !UrlHelper::isValid($url, TRUE)) {
      return NULL;
    }
    return $url;
  }

}

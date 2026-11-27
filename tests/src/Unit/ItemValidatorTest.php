<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\Feed\ItemValidator;
use Drupal\commerce_price\Price;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests normalization to Google's limits.
 */
#[CoversClass(ItemValidator::class)]
#[Group('commerce_merchant_feed')]
final class ItemValidatorTest extends UnitTestCase {

  /**
   * A fixed time for date checks: 2026-11-25 00:00 UTC.
   */
  private const NOW = 1795564800;

  /**
   * Returns a valid minimal item.
   */
  protected function validItem(): FeedItem {
    $item = new FeedItem(1, 1, 'ACME-1', 'en');
    $item->set('id', 'ACME-1')
      ->set('title', 'Anvil')
      ->set('description', 'An anvil.')
      ->set('link', 'https://shop.example.test/product/1')
      ->set('image_link', 'https://shop.example.test/a.png')
      ->set('availability', 'in_stock')
      ->set('brand', 'Acme')
      ->set('mpn', 'AN-1');
    $item->setPrices(new Price('10.00', 'USD'));
    return $item;
  }

  /**
   * Validates an item and returns its issue codes by severity.
   *
   * @return array<string, string[]>
   *   Codes keyed by severity.
   */
  protected function validate(FeedItem $item, bool $auto = FALSE): array {
    $codes = ['error' => [], 'warning' => []];
    foreach ((new ItemValidator())->validate($item, $auto, self::NOW) as $issue) {
      $codes[$issue->severity->value][] = $issue->code . ':' . $issue->attribute;
    }
    return $codes;
  }

  /**
   * A valid item passes untouched.
   */
  public function testValidItem(): void {
    $item = $this->validItem();
    $this->assertSame(['error' => [], 'warning' => []], $this->validate($item));
    $this->assertSame('Anvil', $item->get('title'));
  }

  /**
   * Required attributes and prices are errors when missing.
   */
  public function testMissingRequired(): void {
    $item = new FeedItem(1, 1, '', 'en');
    $codes = $this->validate($item);
    foreach ([
      'missing_required:id',
      'missing_required:title',
      'missing_required:description',
      'missing_required:link',
      'missing_image:image_link',
      'missing_required:availability',
      'missing_required:price',
      'missing_brand:brand',
    ] as $code) {
      $this->assertContains($code, $codes['error']);
    }
  }

  /**
   * HTML is reduced to clean single-line text; plain text is kept literally.
   */
  public function testPlainText(): void {
    $this->assertSame('A heavy anvil & stand. Made up.', ItemValidator::htmlToText("<p>A <strong>heavy</strong> anvil &amp; stand.</p>\n<p>Made up.</p><script>alert(1)</script>"));
    $this->assertSame('Tab separated', ItemValidator::plainText("Tab\tseparated\x07"), 'Control characters XML forbids are removed.');
    $this->assertSame('caf?', str_replace(mb_chr(0xFFFD), '?', ItemValidator::plainText("caf\xE9")), 'Invalid UTF-8 is scrubbed.');
    // Plain text keeps angle brackets and entity-like text as typed.
    $this->assertSame('Ratio <2:1> gearbox, AT&amp;T', ItemValidator::plainText('Ratio <2:1> gearbox, AT&amp;T'));
  }

  /**
   * A title without spaces is cut to exactly the limit, ellipsis included.
   */
  public function testTruncationWithoutWordBoundary(): void {
    $item = $this->validItem()->set('title', str_repeat('A', 200))->set('description', str_repeat('B', 6000));
    $codes = $this->validate($item);
    $this->assertContains('truncated:title', $codes['warning']);
    $this->assertSame(150, mb_strlen($item->get('title')));
    $this->assertStringEndsWith('…', $item->get('title'));
    $this->assertSame(5000, mb_strlen($item->get('description')));
  }

  /**
   * Attributes added by subscribers must be plain text within limits.
   */
  public function testCustomAttributes(): void {
    $item = $this->validItem()
      ->set('promotion_note', "Winter\x0B sale")
      ->set('tags', ['heavy', 'steel'])
      ->set('too_long', str_repeat('x', 1001))
      ->set('object', new \ArrayObject())
      ->set('empty_note', '  ');
    $codes = $this->validate($item);
    $this->assertSame('Winter sale', $item->get('promotion_note'));
    $this->assertSame(['heavy', 'steel'], $item->get('tags'));
    foreach (['too_long', 'object', 'empty_note'] as $name) {
      $this->assertFalse($item->has($name), $name);
      $this->assertContains('invalid_custom_attribute:' . $name, $codes['warning']);
    }
  }

  /**
   * A variant without any variant attribute is reported.
   */
  public function testVariantAttributes(): void {
    $item = $this->validItem()->set('item_group_id', 'product-3');
    $this->assertContains('missing_variant_attribute:item_group_id', $this->validate($item)['warning']);
    $item = $this->validItem()->set('item_group_id', 'product-3')->set('size', 'L');
    $this->assertNotContains('missing_variant_attribute:item_group_id', $this->validate($item)['warning']);
  }

  /**
   * Image formats Google does not take are dropped; private files flagged.
   */
  public function testImageFormats(): void {
    $item = $this->validItem()
      ->set('image_link', 'https://shop.example.test/styles/large/public/anvil.jpg.avif?itok=x')
      ->set('additional_image_link', [
        'https://shop.example.test/logo.svg',
        'https://shop.example.test/system/files/side.png',
        'https://cdn.example.test/img/123',
      ]);
    $codes = $this->validate($item);
    $this->assertFalse($item->has('image_link'));
    $this->assertContains('unsupported_image:image_link', $codes['warning']);
    $this->assertContains('missing_image:image_link', $codes['error']);
    $this->assertSame(['https://shop.example.test/system/files/side.png', 'https://cdn.example.test/img/123'], $item->get('additional_image_link'), 'URLs without an extension are kept.');
    $this->assertContains('private_image:additional_image_link', $codes['warning']);
  }

  /**
   * Over-long text is shortened at a word with a warning.
   */
  public function testTruncation(): void {
    $item = $this->validItem()->set('title', str_repeat('anvil ', 40));
    $codes = $this->validate($item);
    $this->assertContains('truncated:title', $codes['warning']);
    $this->assertLessThanOrEqual(150, mb_strlen($item->get('title')));
    $this->assertStringEndsWith('anvil…', $item->get('title'));
  }

  /**
   * Over-long identifiers are dropped or refused, never shortened.
   */
  public function testIdentifiersAreNeverShortened(): void {
    $item = $this->validItem()->set('mpn', str_repeat('M', 71))->set('item_group_id', str_repeat('G', 51));
    $codes = $this->validate($item);
    $this->assertContains('too_long:mpn', $codes['warning']);
    $this->assertContains('too_long:item_group_id', $codes['warning']);
    $this->assertNull($item->get('mpn'));

    $item = $this->validItem()->set('id', str_repeat('X', 51));
    $this->assertContains('invalid_id:id', $this->validate($item)['error']);
  }

  /**
   * GTINs from GS1's rules.
   *
   * @return array<string, array{string, bool}>
   *   Test cases: GTIN and whether it is valid.
   */
  public static function gtinProvider(): array {
    return [
      'UPC-A' => ['036000291452', TRUE],
      'UPC-A with spaces and dashes' => ['0 36000-29145 2', TRUE],
      'EAN-13' => ['4006381333931', TRUE],
      'EAN-8' => ['96385074', TRUE],
      'GTIN-14' => ['10036000291459', TRUE],
      'ISBN-13' => ['9780306406157', TRUE],
      'wrong check digit' => ['036000291453', FALSE],
      'wrong length' => ['12345', FALSE],
      'letters' => ['03600029145A', FALSE],
      'restricted circulation 2' => ['2012345678903', FALSE],
      'restricted UPC prefix 4' => ['412345678903', FALSE],
      'coupon 99' => ['9912345678909', FALSE],
      'coupon 05' => ['512345678900', FALSE],
    ];
  }

  /**
   * Tests GTIN validation.
   */
  #[DataProvider('gtinProvider')]
  public function testGtin(string $gtin, bool $valid): void {
    if ($valid && !ItemValidator::gtinCheckDigitValid((string) preg_replace('/\D/', '', $gtin))) {
      $this->fail('The fixture ' . $gtin . ' has a bad check digit.');
    }
    $this->assertSame($valid, ItemValidator::gtinProblem($gtin) === NULL);
    $item = $this->validItem()->set('gtin', $gtin);
    $codes = $this->validate($item);
    if ($valid) {
      $this->assertSame((string) preg_replace('/[\s-]/', '', $gtin), $item->get('gtin'));
    }
    else {
      $this->assertContains('invalid_gtin:gtin', $codes['warning']);
      $this->assertNull($item->get('gtin'));
    }
  }

  /**
   * Enum values are case-insensitive; unknown ones are dropped.
   */
  public function testEnums(): void {
    $item = $this->validItem()->set('condition', ' Refurbished ')->set('gender', 'other');
    $codes = $this->validate($item);
    $this->assertSame('refurbished', $item->get('condition'));
    $this->assertNull($item->get('gender'));
    $this->assertContains('invalid_value:gender', $codes['warning']);
  }

  /**
   * Image URLs must be absolute http(s); lists are capped and deduplicated.
   */
  public function testUrls(): void {
    $images = [
      'https://shop.example.test/1.png',
      'https://shop.example.test/1.png',
      'ftp://shop.example.test/x.png',
      '/relative.png',
    ];
    for ($i = 2; $i <= 12; $i++) {
      $images[] = 'https://shop.example.test/' . $i . '.png';
    }
    $item = $this->validItem()->set('additional_image_link', $images)->set('image_link', 'javascript:alert(1)');
    $codes = $this->validate($item);
    $this->assertCount(10, $item->get('additional_image_link'));
    $this->assertSame('https://shop.example.test/1.png', $item->get('additional_image_link')[0]);
    $this->assertContains('invalid_url:additional_image_link', $codes['warning']);
    $this->assertContains('too_many_values:additional_image_link', $codes['warning']);
    $this->assertContains('missing_image:image_link', $codes['error']);
    $this->assertSame('https://shop.example.test/a%20b.png', ItemValidator::cleanUrl('https://shop.example.test/a b.png'));
  }

  /**
   * Weights outside Google's range are dropped.
   */
  public function testWeights(): void {
    $item = $this->validItem()->set('shipping_weight', [
      'value' => '2001',
      'unit' => 'lb',
    ])->set('product_weight', ['value' => '3', 'unit' => 'kg']);
    $codes = $this->validate($item);
    $this->assertContains('out_of_range:shipping_weight', $codes['warning']);
    $this->assertSame(['value' => '3', 'unit' => 'kg'], $item->get('product_weight'));
  }

  /**
   * Preorders need a date; dates more than a year out are warned about.
   */
  public function testAvailabilityDate(): void {
    $item = $this->validItem()->set('availability', 'preorder');
    $this->assertContains('missing_availability_date:availability_date', $this->validate($item)['error']);

    $item = $this->validItem()->set('availability', 'preorder')->set('availability_date', self::NOW + 400 * 86400);
    $codes = $this->validate($item);
    $this->assertSame([], $codes['error']);
    $this->assertContains('date_too_far:availability_date', $codes['warning']);
  }

  /**
   * The automatic identifier_exists is "no" only without GTIN and MPN.
   */
  public function testAutomaticIdentifierExists(): void {
    $item = $this->validItem()->remove('mpn')->remove('brand');
    $codes = $this->validate($item, TRUE);
    $this->assertFalse($item->get('identifier_exists'));
    $this->assertSame([], $codes['error'], 'Without identifiers, a brand is not required.');

    $item = $this->validItem();
    $this->validate($item, TRUE);
    $this->assertNull($item->get('identifier_exists'), 'With an MPN nothing is set.');

    $item = $this->validItem()->set('gtin', '036000291452')->set('identifier_exists', FALSE);
    $this->assertContains('identifier_conflict:identifier_exists', $this->validate($item)['warning']);
    $this->assertNull($item->get('identifier_exists'));
  }

}

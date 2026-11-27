<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\GoogleTsv;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the tab-delimited feed against Google's text feed rules.
 *
 * @see https://support.google.com/merchants/answer/160567
 */
#[CoversClass(GoogleTsv::class)]
#[Group('commerce_merchant_feed')]
final class GoogleTsvTest extends UnitTestCase {

  use FeedItemFixtureTrait;

  /**
   * The columns used here.
   */
  private const COLUMNS = [
    'id',
    'title',
    'description',
    'additional_image_link',
    'price',
    'sale_price',
    'availability_date',
    'identifier_exists',
    'shipping_weight',
    'shipping',
    'native_commerce',
    'pattern',
  ];

  /**
   * Returns the format plugin.
   */
  protected function format(): GoogleTsv {
    return new GoogleTsv([], 'google_tsv', [
      'label' => 'Google TSV',
      'filename' => 'google.tsv',
      'mimeType' => 'text/tab-separated-values',
    ]);
  }

  /**
   * The header names attributes and group sub-attributes.
   */
  public function testHeader(): void {
    $header = $this->format()->header($this->context(self::COLUMNS));
    $this->assertSame("id\ttitle\tdescription\tadditional_image_link\tprice\tsale_price\tavailability_date\tidentifier_exists\tshipping_weight\tshipping(country:service:price:min_handling_time:max_handling_time:min_transit_time:max_transit_time)\tnative_commerce(checkout_eligibility)\tpattern\n", $header);
  }

  /**
   * Rows have one cell per column, with no tabs or line breaks inside.
   */
  public function testRow(): void {
    $item = $this->item()->set('description', "Line one\nLine\ttwo\r\nthree");
    $row = $this->format()->item($item, $this->context(self::COLUMNS));
    $this->assertStringEndsWith("\n", $row);
    $cells = explode("\t", rtrim($row, "\n"));
    $this->assertCount(count(self::COLUMNS), $cells);
    $cells = array_combine(self::COLUMNS, $cells);
    $this->assertSame('Line one Line two three', $cells['description']);
    $this->assertSame('https://shop.example.test/files/side.png,https://shop.example.test/files/a%2Cb.png', $cells['additional_image_link'], 'Commas inside URLs are encoded so the list splits correctly.');
    $this->assertSame('129.00 USD', $cells['price']);
    $this->assertSame('2027-01-15T09:30Z', $cells['availability_date']);
    $this->assertSame('yes', $cells['identifier_exists']);
    $this->assertSame('52.5 kg', $cells['shipping_weight']);
    $this->assertSame('US:Freight:49.00 USD:1:3:2:5', $cells['shipping']);
    $this->assertSame('true', $cells['native_commerce']);
    $this->assertSame('', $cells['pattern'], 'An attribute without a value is an empty cell.');
  }

  /**
   * Colons cannot break the shipping sub-attribute order.
   */
  public function testShippingValuesAreSanitized(): void {
    $item = $this->item();
    $rates = $item->get('shipping');
    $rates[0]['service'] = 'Next: day';
    $item->set('shipping', $rates);
    $row = $this->format()->item($item, $this->context(['shipping']));
    $this->assertSame("US:Next  day:49.00 USD:1:3:2:5\n", $row);
  }

  /**
   * The TSV format has no footer.
   */
  public function testFooter(): void {
    $this->assertSame('', $this->format()->footer($this->context()));
  }

}

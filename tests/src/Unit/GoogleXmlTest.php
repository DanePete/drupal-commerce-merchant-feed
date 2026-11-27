<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\GoogleXml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the XML feed against Google's RSS 2.0 product data format.
 *
 * @see https://support.google.com/merchants/answer/160589
 */
#[CoversClass(GoogleXml::class)]
#[Group('commerce_merchant_feed')]
final class GoogleXmlTest extends UnitTestCase {

  use FeedItemFixtureTrait;

  /**
   * Returns the format plugin.
   */
  protected function format(): GoogleXml {
    return new GoogleXml([], 'google_xml', [
      'label' => 'Google XML',
      'filename' => 'google.xml',
      'mimeType' => 'application/xml; charset=utf-8',
    ]);
  }

  /**
   * Parses header, item and footer as one document.
   */
  protected function document(): \DOMXPath {
    $format = $this->format();
    $context = $this->context();
    $xml = $format->header($context) . $format->item($this->item(), $context) . $format->item($this->item(), $context) . $format->footer($context);
    $document = new \DOMDocument();
    $this->assertTrue($document->loadXML($xml), 'Header, items and footer concatenate into well-formed XML.');
    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('g', GoogleXml::NAMESPACE_URI);
    return $xpath;
  }

  /**
   * The channel carries the RSS 2.0 elements Google requires.
   */
  public function testChannel(): void {
    $xpath = $this->document();
    $this->assertSame('2.0', $xpath->evaluate('string(/rss/@version)'));
    $this->assertSame('http://base.google.com/ns/1.0', $xpath->document->documentElement->lookupNamespaceURI('g'));
    $this->assertSame('Acme & Sons', $xpath->evaluate('string(/rss/channel/title)'), 'Ampersands are escaped and survive parsing.');
    $this->assertSame('https://shop.example.test', $xpath->evaluate('string(/rss/channel/link)'));
    $this->assertSame('Anvils <and> more', $xpath->evaluate('string(/rss/channel/description)'));
    $this->assertSame(2, $xpath->query('/rss/channel/item')->length);
  }

  /**
   * Every attribute is written in Google's syntax.
   */
  public function testItemAttributes(): void {
    $xpath = $this->document();
    $value = static fn (string $path): string => (string) $xpath->evaluate('string(/rss/channel/item[1]/' . $path . ')');
    $this->assertSame('ACME-ANVIL-RED', $value('g:id'));
    $this->assertSame('Acme anvil, red & "heavy" <50 kg>', $value('g:title'));
    $this->assertSame('129.00 USD', $value('g:price'));
    $this->assertSame('99.50 USD', $value('g:sale_price'));
    $this->assertSame('preorder', $value('g:availability'));
    $this->assertSame('2027-01-15T09:30Z', $value('g:availability_date'));
    $this->assertSame('yes', $value('g:identifier_exists'));
    $this->assertSame('no', $value('g:adult'));
    $this->assertSame('52.5 kg', $value('g:shipping_weight'));
    $this->assertSame('1', $value('g:min_handling_time'));
    $this->assertSame('3', $value('g:max_handling_time'));
    $this->assertSame('Tools > Anvils', $value('g:product_type'));
  }

  /**
   * Repeated attributes repeat the element; groups nest sub-attributes.
   */
  public function testRepeatedAndGroupAttributes(): void {
    $xpath = $this->document();
    $images = $xpath->query('/rss/channel/item[1]/g:additional_image_link');
    $this->assertSame(2, $images->length, 'One element per additional image, never a joined list.');
    $this->assertSame('https://shop.example.test/files/a,b.png', $images->item(1)->textContent);

    $this->assertSame('US', $xpath->evaluate('string(/rss/channel/item[1]/g:shipping/g:country)'));
    $this->assertSame('Freight', $xpath->evaluate('string(/rss/channel/item[1]/g:shipping/g:service)'));
    $this->assertSame('49.00 USD', $xpath->evaluate('string(/rss/channel/item[1]/g:shipping/g:price)'));
    $this->assertSame('2', $xpath->evaluate('string(/rss/channel/item[1]/g:shipping/g:min_transit_time)'));
    $this->assertSame('5', $xpath->evaluate('string(/rss/channel/item[1]/g:shipping/g:max_transit_time)'));
    $this->assertSame('true', $xpath->evaluate('string(/rss/channel/item[1]/g:native_commerce/g:checkout_eligibility)'));
  }

  /**
   * Attributes added by subscribers are written after the known ones.
   */
  public function testExtraAttributes(): void {
    $item = $this->item()->set('excluded_destination', 'Display_ads')->set('Bad Name!', 'dropped');
    $xml = $this->format()->item($item, $this->context());
    $this->assertStringContainsString('<g:excluded_destination>Display_ads</g:excluded_destination>', $xml);
    $this->assertStringNotContainsString('dropped', $xml, 'Names that are not valid attribute names are skipped.');
  }

}

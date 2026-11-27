<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\Feed\FeedContext;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatBase;
use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\GoogleTsv;
use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\GoogleXml;
use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\OpenAiJsonl;
use Drupal\commerce_price\Price;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * No value can break a feed file, and prices say what Google will show.
 */
#[CoversClass(FeedFormatBase::class)]
#[CoversClass(GoogleXml::class)]
#[CoversClass(GoogleTsv::class)]
#[CoversClass(OpenAiJsonl::class)]
#[Group('commerce_merchant_feed')]
final class FormatSafetyTest extends UnitTestCase {

  use FeedItemFixtureTrait;

  /**
   * A vertical tab and an invalid byte, as an ERP export may carry them.
   */
  private const DIRTY = "Forged\x0B steel \xC3\x28 anvil";

  /**
   * Returns the three formats.
   *
   * @return array<string, \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatBase>
   *   The formats.
   */
  protected function formats(): array {
    $definition = static fn (string $label, string $filename): array => [
      'label' => $label,
      'filename' => $filename,
      'mimeType' => 'text/plain',
    ];
    return [
      'xml' => new GoogleXml([], 'google_xml', $definition('Google XML', 'google.xml')),
      'tsv' => new GoogleTsv([], 'google_tsv', $definition('Google TSV', 'google.tsv')),
      'jsonl' => new OpenAiJsonl([], 'openai_jsonl', $definition('OpenAI', 'openai.jsonl')),
    ];
  }

  /**
   * Returns a context whose channel text is dirty too.
   */
  protected function dirtyContext(): FeedContext {
    return new FeedContext(
      feedId: 'acme_us',
      title: "Acme\x0C anvils",
      description: self::DIRTY,
      siteUrl: 'https://shop.example.test',
      targetCountry: 'US',
      storeCountry: 'US',
      sellerName: 'Acme Anvils',
      currencyCode: 'USD',
      columns: ['id', 'title', 'description'],
    );
  }

  /**
   * Control characters and invalid UTF-8 never reach a file.
   */
  public function testDirtyTextKeepsEveryFileReadable(): void {
    $item = $this->item();
    // A subscriber's attribute bypasses the validator's text cleanup.
    $item->set('promotion_note', self::DIRTY)->set('description', self::DIRTY);
    $context = $this->dirtyContext();
    $formats = $this->formats();

    $xml = $formats['xml']->header($context) . $formats['xml']->item($item, $context) . $formats['xml']->footer($context);
    $document = new \DOMDocument();
    $this->assertTrue(@$document->loadXML($xml), 'The XML file is well-formed.');
    $this->assertStringNotContainsString("\x0B", $xml);
    $this->assertStringNotContainsString("\x0C", $xml);
    $this->assertTrue(mb_check_encoding($xml, 'UTF-8'));

    $tsv = $formats['tsv']->item($item, $context);
    $this->assertTrue(mb_check_encoding($tsv, 'UTF-8'));
    $this->assertStringNotContainsString("\x0B", $tsv);

    $json = $formats['jsonl']->item($item, $context);
    $record = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString("\x0B", (string) $record['description']);
  }

  /**
   * A TSV value starting with a quote is quoted, its quotes doubled.
   */
  public function testTsvQuotesLeadingQuote(): void {
    $item = $this->item();
    $item->set('title', '"Classic" anvil');
    $row = $this->formats()['tsv']->item($item, $this->context(['id', 'title', 'description']));
    $this->assertSame("ACME-ANVIL-RED\t\"\"\"Classic\"\" anvil\"\tForged steel anvil.\n", $row);
  }

  /**
   * Google takes two decimals: three-decimal currencies are rounded.
   */
  public function testThreeDecimalCurrencies(): void {
    $xml = $this->formats()['xml']->item($this->itemPricedIn('12.345', 'KWD'), $this->context());
    $this->assertStringContainsString('<g:price>12.35 KWD</g:price>', $xml, 'Rounded half up, as Google would.');
    $this->assertStringContainsString('<g:price>1500 JPY</g:price>', $this->formats()['xml']->item($this->itemPricedIn('1500', 'JPY'), $this->context()));
  }

  /**
   * OpenAI requires a brand, which Google can do without.
   */
  public function testRequiredAttributes(): void {
    $formats = $this->formats();
    $this->assertSame(['brand'], $formats['jsonl']->requiredAttributes());
    $this->assertSame([], $formats['xml']->requiredAttributes());
    $this->assertSame([], $formats['tsv']->requiredAttributes());
  }

  /**
   * Returns the fixture item priced in another currency.
   */
  protected function itemPricedIn(string $number, string $currency): FeedItem {
    $source = $this->item();
    $item = new FeedItem(7, 3, 'ACME-ANVIL-RED', 'en');
    foreach ($source->getValues() as $name => $value) {
      $item->set($name, $value);
    }
    $item->setPrices(new Price($number, $currency));
    return $item;
  }

}

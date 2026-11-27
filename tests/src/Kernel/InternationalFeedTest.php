<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Feed\ItemBuilder;
use Drupal\commerce_merchant_feed\MerchantApi\ProductInputMapper;
use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\GoogleXml;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Feeds in other languages, scripts, currencies and countries.
 *
 * Nothing in the module assumes English, US dollars or the United States:
 * the feed's language, country and currency come from its configuration, and
 * prices keep the precision of their currency where Google allows it.
 */
#[CoversClass(ItemBuilder::class)]
#[CoversClass(GoogleXml::class)]
#[CoversClass(ProductInputMapper::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class InternationalFeedTest extends MerchantFeedKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['language'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language']);
  }

  /**
   * Adds languages, then rebuilds the container so URLs get their prefixes.
   */
  protected function addLanguages(string ...$langcodes): void {
    foreach ($langcodes as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }
    // KernelTestBase::register() picks up the rebuilt container.
    $this->container->get('kernel')->rebuildContainer();
  }

  /**
   * Generates a feed and returns its items as XPath, plus the JSONL records.
   *
   * @return array{\DOMXPath, list<array<string, mixed>>, string}
   *   The XML items, the OpenAI records and the TSV text.
   */
  protected function generate(string $feed_id): array {
    $feed = MerchantFeed::load($feed_id);
    assert($feed instanceof MerchantFeedInterface);
    $summary = $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertTrue($summary['success']);
    $directory = 'public://commerce_merchant_feed/' . $feed_id . '/';

    $xml = new \DOMDocument();
    $this->assertTrue($xml->loadXML((string) file_get_contents($directory . 'google.xml')));
    $xpath = new \DOMXPath($xml);
    $xpath->registerNamespace('g', GoogleXml::NAMESPACE_URI);

    $records = [];
    foreach (array_filter(explode("\n", (string) file_get_contents($directory . 'openai.jsonl'))) as $line) {
      $records[] = json_decode($line, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    return [$xpath, $records, (string) file_get_contents($directory . 'google.tsv')];
  }

  /**
   * Creates a product in a store, priced in the store's currency.
   *
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The store.
   * @param string $number
   *   The price.
   * @param array<string, mixed> $values
   *   Product values on top of the defaults.
   */
  protected function createStoreProduct(StoreInterface $store, string $number, array $values = []): ProductInterface {
    $variation_values = ['price' => new Price($number, $store->getDefaultCurrencyCode())];
    if (isset($values['langcode'])) {
      $variation_values['langcode'] = $values['langcode'];
    }
    return $this->createProduct($values + ['stores' => [$store]], [$variation_values]);
  }

  /**
   * One catalog, two feeds: German in Germany, English in Ireland, in euros.
   */
  public function testFeedPerLanguage(): void {
    // cspell:ignore Amboss Ambosse schwerer Ständer
    $this->addLanguages('de');
    $store = $this->createStore('Acme Ambosse', 'shop@example.test', 'online', FALSE, 'DE', 'EUR');
    $product = $this->createStoreProduct($store, '19.99');
    $product->addTranslation('de', [
      'title' => 'Acme Amboss',
      'body' => ['value' => '<p>Ein schwerer Amboss mit Ständer.</p>', 'format' => 'plain_text'],
      'field_brand' => 'Acme',
      'field_image' => $product->get('field_image')->getValue(),
      'status' => TRUE,
    ])->save();
    $variation = $this->firstVariation($product);
    $variation->addTranslation('de', [
      'title' => 'Acme Amboss',
      'price' => new Price('19.99', 'EUR'),
      'status' => TRUE,
    ])->save();

    $common = [
      'store' => $store->uuid(),
      'currency_code' => 'EUR',
      'mapping' => [
        'title' => ['source' => 'product:title'],
        'description' => ['source' => 'product:body'],
        'image_link' => ['source' => 'product:field_image'],
        'brand' => ['source' => 'product:field_brand'],
        'condition' => ['source' => 'static', 'value' => 'new'],
      ],
    ];
    $this->createFeed(['id' => 'acme_de', 'label' => 'Acme DE', 'content_language' => 'de', 'target_country' => 'DE'] + $common);
    $this->createFeed(['id' => 'acme_ie', 'label' => 'Acme IE', 'content_language' => 'en', 'target_country' => 'IE'] + $common);

    [$xpath, $records, $tsv] = $this->generate('acme_de');
    $this->assertSame(1, $xpath->query('/rss/channel/item')->length);
    $this->assertSame('Acme Amboss', $xpath->evaluate('string(//item/g:title)'));
    $this->assertSame('Ein schwerer Amboss mit Ständer.', $xpath->evaluate('string(//item/g:description)'));
    $this->assertSame('19.99 EUR', $xpath->evaluate('string(//item/g:price)'));
    $this->assertStringStartsWith('https://shop.example.test/de/product/' . $product->id(), $xpath->evaluate('string(//item/g:link)'), 'The link opens the German page.');
    $this->assertSame('Acme Amboss', $records[0]['title']);
    $this->assertSame(['DE'], $records[0]['target_countries']);
    $this->assertStringContainsString("Acme Amboss\tEin schwerer Amboss mit Ständer.", $tsv);

    [$xpath] = $this->generate('acme_ie');
    $this->assertSame('Acme anvil', $xpath->evaluate('string(//item/g:title)'));
    $this->assertSame('19.99 EUR', $xpath->evaluate('string(//item/g:price)'));
    $this->assertStringStartsWith('https://shop.example.test/product/' . $product->id(), $xpath->evaluate('string(//item/g:link)'));

    // The Merchant API gets Google's two-letter language and the country as
    // the default feed label.
    $feed = MerchantFeed::load('acme_de');
    assert($feed instanceof MerchantFeedInterface);
    $context = $this->container->get('commerce_merchant_feed.item_builder')->prepare($feed);
    $item = $this->container->get('commerce_merchant_feed.item_builder')->build($this->firstVariation($product), $context)->item;
    $this->assertNotNull($item);
    $input = $this->container->get('commerce_merchant_feed.product_input_mapper')->map($item, $feed);
    $this->assertSame('de', $input['contentLanguage']);
    $this->assertSame('DE', $input['feedLabel']);
    $this->assertSame(['amountMicros' => '19990000', 'currencyCode' => 'EUR'], $input['productAttributes']['price']);
  }

  /**
   * Right-to-left text and non-Latin scripts pass through every format intact.
   */
  public function testRightToLeftContent(): void {
    $this->addLanguages('ar');
    $store = $this->createStore('Acme', 'shop@example.test', 'online', FALSE, 'SA', 'SAR');
    // Made-up Arabic copy, meaning "Acme anvil" and "A heavy anvil".
    // cspell:ignore سندان أكمي ثقيل
    $this->createStoreProduct($store, '75.00', [
      'langcode' => 'ar',
      'title' => 'سندان أكمي',
      'body' => ['value' => '<p>سندان ثقيل.</p>', 'format' => 'plain_text'],
    ]);
    $this->createFeed([
      'id' => 'acme_sa',
      'store' => $store->uuid(),
      'content_language' => 'ar',
      'target_country' => 'SA',
      'currency_code' => 'SAR',
      'mapping' => [
        'title' => ['source' => 'product:title'],
        'description' => ['source' => 'product:body'],
        'image_link' => ['source' => 'product:field_image'],
        'brand' => ['source' => 'product:field_brand'],
      ],
    ]);

    [$xpath, $records, $tsv] = $this->generate('acme_sa');
    $this->assertSame('سندان أكمي', $xpath->evaluate('string(//item/g:title)'));
    $this->assertSame('سندان ثقيل.', $xpath->evaluate('string(//item/g:description)'));
    $this->assertSame('75.00 SAR', $xpath->evaluate('string(//item/g:price)'));
    $this->assertSame('سندان أكمي', $records[0]['title']);
    $this->assertStringContainsString('سندان أكمي', $tsv, 'The TSV is UTF-8, not escaped.');
  }

  /**
   * Prices keep their currency's precision where Google allows it.
   *
   * None for yen; dinar keeps three decimals in the API but two in files,
   * which is all Google takes there.
   */
  public function testCurrencyPrecision(): void {
    $builder = $this->container->get('commerce_merchant_feed.item_builder');
    $mapper = $this->container->get('commerce_merchant_feed.product_input_mapper');
    $xml = $this->container->get('plugin.manager.commerce_merchant_feed.format')->createInstance('google_xml');
    $cases = [
      ['JP', 'JPY', '1500', '1500 JPY', '1500000000'],
      ['KW', 'KWD', '12.345', '12.35 KWD', '12345000'],
    ];
    foreach ($cases as [$country, $currency, $number, $feed_price, $micros]) {
      $store = $this->createStore('Acme ' . $country, 'shop@example.test', 'online', FALSE, $country, $currency);
      $product = $this->createStoreProduct($store, $number);
      $feed = $this->createFeed([
        'id' => 'acme_' . strtolower($country),
        'store' => $store->uuid(),
        'target_country' => $country,
        'currency_code' => $currency,
      ]);
      $context = $builder->prepare($feed);
      $result = $builder->build($this->firstVariation($product), $context);
      $this->assertTrue($result->isIncluded(), $currency);
      $this->assertStringContainsString('<g:price>' . $feed_price . '</g:price>', $xml->item($result->item, $context->feedContext));
      $this->assertSame(['amountMicros' => $micros, 'currencyCode' => $currency], $mapper->map($result->item, $feed)['productAttributes']['price']);
    }
  }

}

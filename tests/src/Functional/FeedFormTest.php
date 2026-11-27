<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Functional;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Form\MerchantFeedForm;
use Drupal\commerce_product\Entity\ProductAttribute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Creates, validates, edits and deletes feeds through the admin form.
 */
#[CoversClass(MerchantFeedForm::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class FeedFormTest extends MerchantFeedBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce_merchant_feed',
      'administer commerce_store',
      'access administration pages',
    ]));
  }

  /**
   * Returns valid values for a new feed.
   *
   * @return array<string, string|int|bool>
   *   Form values.
   */
  protected function values(): array {
    return [
      'label' => 'Acme US',
      'id' => 'acme_us',
      'store' => $this->store->uuid(),
      'content_language' => 'en',
      'target_country' => 'US',
      'currency_code' => 'USD',
      'site_url' => 'https://shop.example.test/',
      'seller_name' => 'Acme Anvils',
      'formats[google_xml]' => TRUE,
      'formats[openai_jsonl]' => TRUE,
      'file_scheme' => 'private',
      'mapping[brand][source]' => 'product:field_brand',
      'mapping[image_link][source]' => 'product:field_image',
      'mapping[custom_label_0][source]' => 'static',
      'mapping[custom_label_0][value]' => 'Winter sale',
      'mapping[condition][source]' => 'static',
      'mapping[condition][value]' => 'refurbished',
      'availability[plugin]' => 'always_in_stock',
      'shipping[handling_min]' => '1',
      'shipping[handling_max]' => '3',
    ];
  }

  /**
   * A feed is created with sensible defaults and the chosen settings.
   */
  public function testCreateAndEdit(): void {
    // A Commerce product attribute: the variant axis the feed should map.
    $attribute = ProductAttribute::create(['id' => 'color', 'label' => 'Color']);
    $attribute->save();
    $this->container->get('commerce_product.attribute_field_manager')->createField($attribute, 'default');

    $this->drupalGet('admin/commerce/config/merchant-feeds');
    $this->assertSession()->pageTextContains('There are no merchant feeds yet.');
    $this->clickLink('Add merchant feed');
    $this->assertSession()->fieldValueEquals('mapping[title][source]', 'variation:title');
    $this->assertSession()->fieldValueEquals('mapping[description][source]', 'product:body');
    $this->assertSession()->fieldValueEquals('mapping[id][source]', 'computed:sku');
    $this->assertSession()->fieldValueEquals('mapping[brand][source]', 'product:field_brand');
    // The image field, not the first text field: a SKU is no image.
    $this->assertSession()->fieldValueEquals('mapping[image_link][source]', 'product:field_image');
    // Fields are offered by their label, not their storage's internal name.
    $this->assertSession()->optionExists('mapping[image_link][source]', 'Images (field_image)');
    $this->assertSession()->fieldValueEquals('mapping[color][source]', 'variation:attribute_color');
    $this->assertSession()->optionExists('mapping[brand][source]', 'computed:store_name');
    $this->assertSession()->fieldValueEquals('merchant_api[refresh_days]', '20');
    $this->assertSession()->fieldValueEquals('merchant_api[max_delete_percent]', '10');
    $this->assertSession()->checkboxNotChecked('use_list_price');
    $this->assertSession()->checkboxNotChecked('probe');
    $this->assertSession()->elementExists('css', 'table caption:contains("Attribute sources")');

    $this->submitForm($this->values(), 'Save');
    $this->assertSession()->pageTextContains('Created the Acme US merchant feed.');

    $feed = MerchantFeed::load('acme_us');
    $this->assertNotNull($feed);
    $this->assertSame('https://shop.example.test', $feed->getSiteUrl(), 'The trailing slash is dropped.');
    $this->assertSame(['google_xml', 'openai_jsonl'], $feed->getFormats());
    $this->assertSame('private', $feed->getFileScheme());
    $this->assertSame(['source' => 'static', 'value' => 'Winter sale'], $feed->getAttributeSource('custom_label_0'));
    $this->assertSame(['source' => 'product:field_brand'], $feed->getAttributeSource('brand'));
    $this->assertSame(['source' => 'variation:attribute_color'], $feed->getAttributeSource('color'));
    $this->assertSame(1, $feed->getShippingSettings()['handling_min']);
    $this->assertNull($feed->getShippingSettings()['transit_max']);
    $this->assertFalse($feed->isPriceProbeEnabled());
    $this->assertFalse($feed->useListPrice());
    $this->assertSame(20, $feed->getRefreshDays());
    $this->assertSame('US', $feed->getFeedLabel());

    // The list shows the feed and its files.
    $this->assertSession()->addressEquals('admin/commerce/config/merchant-feeds');
    $this->assertSession()->pageTextContains('Acme US');
    $this->assertSession()->linkExists('google.xml');
    $this->assertSession()->linkExists('openai.jsonl');

    // Edit: switch availability to a field and the feed label.
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us');
    $this->assertSession()->fieldDisabled('id');
    $this->submitForm([
      'feed_label' => 'us-retail',
      'availability[plugin]' => 'always_in_stock',
      'probe' => TRUE,
      'merchant_api[refresh_days]' => '7',
      'merchant_api[max_delete_percent]' => '25',
    ], 'Save');
    $feed = MerchantFeed::load('acme_us');
    $this->assertSame('US-RETAIL', $feed->getFeedLabel());
    $this->assertTrue($feed->isPriceProbeEnabled());
    $this->assertSame(7, $feed->getRefreshDays());
    $this->assertSame(25, $feed->getDeletionLimit(100));

    // Delete.
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/delete');
    $this->submitForm([], 'Delete');
    $this->assertNull(MerchantFeed::load('acme_us'));
  }

  /**
   * Bad values are refused with messages naming the problem.
   */
  public function testValidation(): void {
    $this->createTokenKey('acme-feed-token-0123456789abcdef');
    $this->drupalGet('admin/commerce/config/merchant-feeds/add');
    $this->submitForm([
      'site_url' => 'https://shop.example.test/shop?x=1',
      'feed_label' => 'bad label!',
      'mapping[adult][source]' => 'static',
      'mapping[adult][value]' => 'maybe',
      'mapping[shipping_weight][source]' => 'static',
      'mapping[shipping_weight][value]' => 'heavy',
      'shipping[handling_min]' => '4',
      'shipping[handling_max]' => '2',
      'file_scheme' => 'public',
      'access_key' => 'acme_feed_token',
      'merchant_api[enabled]' => TRUE,
      'merchant_api[account_id]' => 'abc',
    ] + $this->values(), 'Save');
    $session = $this->assertSession();
    $session->pageTextContains('Enter the site URL as scheme and host only');
    $session->pageTextContains('The feed label may hold up to 20 capital letters');
    $session->pageTextContains('Adult must be yes or no.');
    $session->pageTextContains('Shipping weight must be a number and a unit');
    $session->pageTextContains('The minimum cannot exceed the maximum.');
    $session->pageTextContains('A download token only protects files outside the public file system.');
    $session->pageTextContains('The Merchant Center account ID is a number.');
    $session->pageTextContains('Choose the service account key.');
    $this->assertNull(MerchantFeed::load('acme_us'));

    // A feed must output something.
    $values = [
      'formats[google_xml]' => FALSE,
      'formats[openai_jsonl]' => FALSE,
      'merchant_api[enabled]' => FALSE,
    ] + $this->values();
    $this->submitForm($values, 'Save');
    $session->pageTextContains('Choose at least one file format, or push to the Merchant API.');
  }

  /**
   * The connection check reads the data source through the Merchant API.
   */
  public function testCheckConnection(): void {
    $this->createServiceAccountKey();
    $this->createFeed();
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us');
    $this->submitForm([
      'merchant_api[enabled]' => TRUE,
      'merchant_api[account_id]' => '1234567',
      'merchant_api[data_source_id]' => '7654321',
      'merchant_api[credentials_key]' => 'acme_service_account',
    ], 'Check connection');
    $this->assertSession()->pageTextContains('Connected. Data source: Acme API source (input: API).');
    // Nothing is saved by the check.
    $this->assertFalse(MerchantFeed::load('acme_us')->isMerchantApiEnabled());

    $this->submitForm([], 'Save');
    $feed = MerchantFeed::load('acme_us');
    $this->assertTrue($feed->isMerchantApiEnabled());
    $this->assertSame('accounts/1234567/dataSources/7654321', $feed->getDataSourceName());
  }

}

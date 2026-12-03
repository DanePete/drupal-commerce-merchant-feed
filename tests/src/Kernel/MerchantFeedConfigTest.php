<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\key\Entity\Key;
use Drupal\Tests\SchemaCheckTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the feed config entity: schema, dependencies, removal and uninstall.
 */
#[CoversClass(MerchantFeed::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class MerchantFeedConfigTest extends MerchantFeedKernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * A fully configured feed matches its schema and lists its dependencies.
   */
  public function testSchemaAndDependencies(): void {
    ProductType::create(['id' => 'tools', 'label' => 'Tools', 'variationType' => 'default'])->save();
    Key::create([
      'id' => 'acme_feed_token',
      'label' => 'Feed token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'not-a-real-token-0123456789'],
    ])->save();
    $feed = $this->enableMerchantApi($this->createFeed([
      'product_types' => ['tools'],
      'access_key' => 'acme_feed_token',
      'image_style' => 'large',
      'availability' => [
        'plugin' => 'field',
        'configuration' => [
          'field_name' => 'field_stock',
          'value_map' => [['value' => '0', 'availability' => 'backorder']],
          'fallback' => 'out_of_stock',
        ],
      ],
      'shipping' => [
        'handling_min' => 0,
        'handling_max' => 2,
        'transit_min' => 3,
        'transit_max' => 5,
        'override' => TRUE,
        'override_service' => 'Ground',
        'override_price' => '4.99',
      ],
    ]));

    $config = $this->config('commerce_merchant_feed.feed.acme_us');
    $this->assertConfigSchema($this->container->get('config.typed'), $config->getName(), $config->get());

    $dependencies = $feed->getDependencies();
    $this->assertContains('commerce_product.commerce_product_type.tools', $dependencies['config']);
    $this->assertContains('key.key.acme_feed_token', $dependencies['config']);
    $this->assertContains('key.key.acme_service_account', $dependencies['config']);
    $this->assertContains('image.style.large', $dependencies['config']);
    $this->assertContains('field.storage.commerce_product.field_brand', $dependencies['config']);
    $this->assertContains('field.storage.commerce_product_variation.field_stock', $dependencies['config']);
    $this->assertContains($this->store->getConfigDependencyName(), $dependencies['content']);
    $this->assertArrayNotHasKey('module', $dependencies, 'A feed never lists its own module, and these plugins need no other.');
  }

  /**
   * Deleting what a feed depends on repairs the feed instead of deleting it.
   */
  public function testDependencyRemoval(): void {
    ProductType::create(['id' => 'tools', 'label' => 'Tools', 'variationType' => 'default'])->save();
    $feed = $this->enableMerchantApi($this->createFeed([
      'product_types' => ['default', 'tools'],
      'availability' => [
        'plugin' => 'field',
        'configuration' => ['field_name' => 'field_stock', 'value_map' => [], 'fallback' => 'out_of_stock'],
      ],
    ]));

    ProductType::load('tools')->delete();
    FieldStorageConfig::loadByName('commerce_product', 'field_brand')->delete();
    FieldStorageConfig::loadByName('commerce_product_variation', 'field_stock')->delete();
    Key::load('acme_service_account')->delete();

    $feed = MerchantFeed::load('acme_us');
    $this->assertNotNull($feed, 'The feed survives.');
    $this->assertSame(['default'], $feed->getProductTypes());
    $this->assertNull($feed->getAttributeSource('brand'));
    $this->assertFalse($feed->isMerchantApiEnabled(), 'Without credentials the push is switched off.');
    $this->assertNull($feed->getCredentialsKeyId());
    // Without its stock field the feed cannot know availability; it stops
    // rather than call every product in stock.
    $this->assertFalse($feed->status(), 'The feed is disabled.');
    $this->assertNotSame('field_stock', $feed->getAvailabilityConfiguration()['field_name'] ?? NULL);
  }

  /**
   * Deleting the only product type a feed covers never widens it to all.
   */
  public function testLastProductTypeRemovalDisablesTheFeed(): void {
    ProductType::create(['id' => 'tools', 'label' => 'Tools', 'variationType' => 'default'])->save();
    $this->createFeed(['product_types' => ['tools']]);
    $this->assertTrue(MerchantFeed::load('acme_us')->status());

    ProductType::load('tools')->delete();
    $feed = MerchantFeed::load('acme_us');
    $this->assertNotNull($feed, 'The feed survives.');
    // No product types means every product type: the feed must not go on
    // publishing the whole catalog of the store.
    $this->assertFalse($feed->status(), 'The feed is disabled instead of covering every product type.');
  }

  /**
   * A new feed takes its language, store, country and currency from the site.
   */
  public function testDefaultsFollowTheSite(): void {
    $store = $this->createStore('Acme Japan', 'shop@example.test', 'online', TRUE, 'JP', 'JPY');
    $feed = MerchantFeed::create(['id' => 'acme_jp', 'label' => 'Acme JP']);
    $this->assertSame($store->uuid(), $feed->getStoreUuid(), 'The default store.');
    $this->assertSame('JP', $feed->getTargetCountry());
    $this->assertSame('JPY', $feed->getCurrencyCode());
    $this->assertSame('en', $feed->getContentLanguage(), "The site's default language.");
    $this->assertSame('always_in_stock', $feed->getAvailabilityPluginId(), 'Without Commerce Stock.');
    $this->assertFalse($feed->useListPrice(), 'A list price is often a price never charged.');
    $this->assertFalse($feed->isPriceProbeEnabled(), 'The probe is a diagnostic.');
    $this->assertSame(20, $feed->getRefreshDays());
    $this->assertSame(3, $feed->getDeletionLimit(6));
    $this->assertSame(10, $feed->getDeletionLimit(100));

    // Given values win, and a named store supplies the rest.
    $feed = MerchantFeed::create([
      'id' => 'acme_us',
      'label' => 'Acme US',
      'store' => $this->store->uuid(),
      'target_country' => 'CA',
    ]);
    $this->assertSame('CA', $feed->getTargetCountry());
    $this->assertSame('USD', $feed->getCurrencyCode());
  }

  /**
   * Without Commerce Stock, its availability source is not offered.
   *
   * A feed that still names it (imported from a site that has the module)
   * says what is missing instead of failing obscurely.
   */
  public function testOptionalModuleAbsent(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('commerce_stock'));
    $sources = array_keys($this->container->get('plugin.manager.commerce_merchant_feed.availability_source')->getDefinitions());
    sort($sources);
    $this->assertSame(['always_in_stock', 'field'], $sources);

    $feed = $this->createFeed(['availability' => ['plugin' => 'commerce_stock', 'configuration' => []]]);
    try {
      $this->container->get('commerce_merchant_feed.item_builder')->prepare($feed);
      $this->fail('A missing availability source stops the feed.');
    }
    catch (FeedConfigurationException $e) {
      $this->assertStringContainsString('"commerce_stock"', $e->getMessage());
      $this->assertStringContainsString('is its module installed?', $e->getMessage());
    }
  }

  /**
   * Deleting a feed removes its files, issues and sync state.
   */
  public function testFeedDeletionCleansUp(): void {
    $this->createProduct(['field_brand' => '']);
    $this->createProduct();
    $feed = $this->createFeed();
    $runner = $this->container->get('commerce_merchant_feed.runner');
    $runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertFileExists('public://commerce_merchant_feed/acme_us/google.xml');
    $database = $this->container->get('database');
    $this->assertGreaterThan(0, (int) $database->query('SELECT COUNT(*) FROM {commerce_merchant_feed_issue}')->fetchField());
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {commerce_merchant_feed_offer}')->fetchField(), 'A finished run leaves no item ID claims.');

    $feed->delete();
    $this->assertDirectoryDoesNotExist('public://commerce_merchant_feed/acme_us');
    $this->assertSame(0, (int) $database->query('SELECT COUNT(*) FROM {commerce_merchant_feed_issue}')->fetchField());
    $this->assertNull($runner->getSummary('acme_us', FeedRunner::PIPELINE_GENERATE));
  }

  /**
   * The 1.0.2 update adds the item ID claims table to an existing site.
   */
  public function testUpdateAddsTheClaimsTable(): void {
    $schema = $this->container->get('database')->schema();
    $schema->dropTable('commerce_merchant_feed_offer');
    $this->container->get('module_handler')->loadInclude('commerce_merchant_feed', 'install');
    commerce_merchant_feed_update_11001();
    $this->assertTrue($schema->tableExists('commerce_merchant_feed_offer'));
    // Running it again changes nothing.
    commerce_merchant_feed_update_11001();

    $this->createProduct();
    $summary = $this->container->get('commerce_merchant_feed.runner')->runNow($this->createFeed(), FeedRunner::PIPELINE_GENERATE);
    $this->assertSame(1, $summary['included']);
  }

  /**
   * Uninstalling removes tables, state, queue items and files.
   */
  public function testUninstall(): void {
    $this->installSchema('user', ['users_data']);
    $this->createProduct();
    $feed = $this->createFeed();
    $runner = $this->container->get('commerce_merchant_feed.runner');
    $runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $runner->enqueue($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertSame(1, $this->container->get('queue')->get(FeedRunner::QUEUE)->numberOfItems());

    $this->container->get('module_installer')->uninstall(['commerce_merchant_feed_test', 'commerce_merchant_feed']);

    $schema = $this->container->get('database')->schema();
    $this->assertFalse($schema->tableExists('commerce_merchant_feed_issue'));
    $this->assertFalse($schema->tableExists('commerce_merchant_feed_sync'));
    $this->assertFalse($schema->tableExists('commerce_merchant_feed_dirty'));
    $this->assertFalse($schema->tableExists('commerce_merchant_feed_offer'));
    $this->assertSame([], $this->container->get('keyvalue')->get('commerce_merchant_feed.run')->getAll());
    $this->assertSame([], $this->container->get('keyvalue')->get('commerce_merchant_feed.status')->getAll());
    $this->assertSame(0, (int) $this->container->get('database')->query("SELECT COUNT(*) FROM {queue} WHERE name = :name", [
      ':name' => FeedRunner::QUEUE,
    ])->fetchField());
    $this->assertDirectoryDoesNotExist('public://commerce_merchant_feed');
    $this->assertNull($this->container->get('config.factory')->get('commerce_merchant_feed.feed.acme_us')->get('id'));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\EventSubscriber\StockChangeSubscriber;
use Drupal\commerce_merchant_feed\Plugin\AvailabilitySource\CommerceStock;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_stock\StockTransactionsInterface;
use Drupal\commerce_stock_local\Entity\StockLocation;
use Drupal\Tests\commerce_merchant_feed\Traits\ExtensionAvailabilityTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reads availability from real Commerce Stock local storage.
 */
#[CoversClass(CommerceStock::class)]
#[CoversClass(StockChangeSubscriber::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class CommerceStockAvailabilityTest extends MerchantFeedKernelTestBase {

  use ExtensionAvailabilityTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'entity_reference_revisions',
    'profile',
    'state_machine',
    'commerce_number_pattern',
    'commerce_order',
    'commerce_stock',
    'commerce_stock_local',
  ];

  /**
   * The stock location.
   */
  protected StockLocation $location;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Commerce Stock is an optional integration, and it has no Commerce 4
    // release yet, so a Drupal 12 site cannot have it. Skip only when the
    // modules are truly not on disk; wherever they are, this test runs.
    $this->requireModules(['commerce_stock', 'commerce_stock_local'], 'it has no Commerce 4 release, so a Drupal 12 site cannot have it');
    parent::setUp();
    $this->installEntitySchema('commerce_stock_location_type');
    $this->installEntitySchema('commerce_stock_location');
    $this->installConfig(['commerce_stock', 'commerce_stock_local']);
    $this->installSchema('commerce_stock_local', [
      'commerce_stock_transaction_type',
      'commerce_stock_transaction',
      'commerce_stock_location_level',
    ]);
    $this->location = StockLocation::create(['name' => 'Acme warehouse', 'status' => 1, 'type' => 'default']);
    $this->location->save();
    $this->config('commerce_stock.service_manager')->set('default_service_id', 'local_stock')->save();
  }

  /**
   * Stock levels map on to Google availability values.
   */
  public function testStockLevels(): void {
    $stocked = $this->firstVariation($this->createProduct());
    $empty = $this->firstVariation($this->createProduct());
    $always = $this->firstVariation($this->createProduct([], [['commerce_stock_always_in_stock' => TRUE]]));
    $this->container->get('commerce_stock.service_manager')->receiveStock($stocked, $this->location->id(), '', 3, 10.0, 'USD');

    $this->assertTrue($this->container->get('plugin.manager.commerce_merchant_feed.availability_source')->hasDefinition('commerce_stock'), 'Offered while Commerce Stock is installed.');
    $feed = $this->createFeed([
      'availability' => ['plugin' => 'commerce_stock', 'configuration' => ['zero_availability' => 'out_of_stock']],
    ]);
    $this->assertSame('in_stock', $this->build($feed, $stocked)->item->get('availability'));
    $this->assertSame('out_of_stock', $this->build($feed, $empty)->item->get('availability'));
    $this->assertSame('in_stock', $this->build($feed, $always)->item->get('availability'));

    $feed->set('availability', [
      'plugin' => 'commerce_stock',
      'configuration' => ['zero_availability' => 'backorder'],
    ])->save();
    $this->assertSame('backorder', $this->build($feed, $empty)->item->get('availability'));
    $this->assertContains('module', array_keys($feed->getDependencies()));
    $this->assertContains('commerce_stock', $feed->getDependencies()['module']);

    // A new feed uses stock levels without being told to.
    $this->assertSame('commerce_stock', MerchantFeed::create(['id' => 'acme_new', 'label' => 'New'])->getAvailabilityPluginId());
  }

  /**
   * Uninstalling Commerce Stock disables a feed that reads it, not deletes it.
   *
   * Deleting the feed would delete its files and what it knows it pushed,
   * leaving Merchant Center's copies with nothing to update or remove them.
   */
  public function testUninstallingStockDisablesTheFeed(): void {
    $feed = $this->createFeed([
      'availability' => ['plugin' => 'commerce_stock', 'configuration' => ['zero_availability' => 'out_of_stock']],
    ]);
    $modules = ['commerce_stock_local', 'commerce_stock'];
    $changes = $this->container->get('config.manager')->getConfigEntitiesToChangeOnDependencyRemoval('module', $modules);
    $names = static fn (array $entities): array => array_map(static fn ($entity): string => $entity->getConfigDependencyName(), $entities);
    $this->assertNotContains($feed->getConfigDependencyName(), $names($changes['delete']), 'The feed is not deleted.');
    $updated = array_values(array_filter($changes['update'], static fn ($entity): bool => $entity->getConfigDependencyName() === $feed->getConfigDependencyName()));
    $this->assertCount(1, $updated);
    $this->assertFalse($updated[0]->status(), 'It stops until an admin chooses another availability source.');
    $this->assertSame('always_in_stock', $updated[0]->getAvailabilityPluginId());
  }

  /**
   * A stock movement reaches Merchant Center without a variation save.
   */
  public function testStockTransactionIsPushedSoon(): void {
    $variation = $this->firstVariation($this->createProduct());
    $this->container->get('commerce_stock.service_manager')->receiveStock($variation, $this->location->id(), '', 3, 10.0, 'USD');
    $feed = $this->enableMerchantApi($this->createFeed([
      'formats' => [],
      'availability' => ['plugin' => 'commerce_stock', 'configuration' => ['zero_availability' => 'out_of_stock']],
    ]));
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame('IN_STOCK', $this->fakeGoogle()['inserted'][0]['productAttributes']['availability']);
    $this->setFakeGoogle(['requests' => [], 'inserted' => [], 'deleted' => []]);

    // Selling out records a stock transaction; the variation is not saved.
    $this->container->get('commerce_stock.service_manager')->createTransaction($variation, $this->location->id(), '', -3, 10.0, 'USD', StockTransactionsInterface::STOCK_SALE, []);
    $this->assertSame(1, $this->container->get('commerce_merchant_feed.change_tracker')->pending('acme_us'), 'The variation is marked.');
    $this->container->get('commerce_merchant_feed.change_sync')->process('acme_us');
    $this->assertSame('OUT_OF_STOCK', $this->fakeGoogle()['inserted'][0]['productAttributes']['availability']);
  }

}

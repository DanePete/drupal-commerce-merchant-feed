<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\Run\ChangeSync;
use Drupal\commerce_merchant_feed\Run\ChangeTracker;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Plugin\QueueWorker\FeedChunkWorker;
use Drupal\commerce_merchant_feed\Run\RetryLaterException;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pushes saved products soon after the save, through the queue.
 */
#[CoversClass(ChangeSync::class)]
#[CoversClass(ChangeTracker::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class ChangeSyncTest extends MerchantFeedKernelTestBase {

  /**
   * Returns the offer IDs the fake received.
   *
   * @return string[]
   *   The offer IDs.
   */
  protected function inserted(): array {
    return array_map(static fn (array $input): string => $input['offerId'], $this->fakeGoogle()['inserted']);
  }

  /**
   * Clears what the fake recorded.
   */
  protected function resetFake(): void {
    $this->setFakeGoogle(['requests' => [], 'inserted' => [], 'deleted' => []]);
  }

  /**
   * Runs the queue as cron would.
   */
  protected function runQueue(): void {
    $this->container->get('cron')->run();
  }

  /**
   * A saved variation is pushed on the next cron run; others are not.
   */
  public function testSavedVariationIsPushed(): void {
    $first = $this->createProduct();
    $this->createProduct();
    // Interval 0: cron starts no full push, so only the change sync runs.
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $tracker = $this->container->get('commerce_merchant_feed.change_tracker');
    $tracker->deleteFeed('acme_us');
    $this->resetFake();

    $variation = $this->firstVariation($first);
    $variation->setPrice(new Price('17.49', 'USD'))->save();
    $this->assertSame(1, $tracker->pending('acme_us'));
    $this->assertSame(1, $this->container->get('queue')->get(FeedRunner::QUEUE)->numberOfItems(), 'One queue item per feed.');

    // A second save in the same batch adds no queue item.
    $variation->setPrice(new Price('17.29', 'USD'))->save();
    $this->assertSame(1, $this->container->get('queue')->get(FeedRunner::QUEUE)->numberOfItems());

    $this->runQueue();
    $this->assertSame(['ACME-0001'], $this->inserted());
    $this->assertSame(['amountMicros' => '17290000', 'currencyCode' => 'USD'], $this->fakeGoogle()['inserted'][0]['productAttributes']['price']);
    $this->assertSame(0, $tracker->pending('acme_us'));
    $this->assertSame(0, $this->container->get('queue')->get(FeedRunner::QUEUE)->numberOfItems());

    // Saving without a real change sends nothing.
    $this->resetFake();
    $this->firstVariation($first)->save();
    $this->runQueue();
    $this->assertSame([], $this->inserted(), 'The unchanged payload is skipped.');
  }

  /**
   * Unpublished and deleted products are deleted from Merchant Center.
   */
  public function testRemovalsAreDeleted(): void {
    $unpublished = $this->createProduct();
    $deleted = $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->resetFake();

    $unpublished->setUnpublished()->save();
    $deleted->delete();
    $this->runQueue();
    $expected = [
      MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME-0001'),
      MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME-0002'),
    ];
    $actual = $this->fakeGoogle()['deleted'];
    sort($actual);
    $this->assertSame($expected, $actual);
    $this->assertSame([], $this->container->get('commerce_merchant_feed.sync_store')->counts('acme_us'));
  }

  /**
   * A saved product moved to another data source leaves no copy behind.
   */
  public function testDataSourceChangeDeletesTheOldCopy(): void {
    $product = $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $feed->set('merchant_api', ['data_source_id' => '7654322'] + $feed->get('merchant_api'))->save();
    $this->setFakeGoogle(['requests' => [], 'inserted' => [], 'deleted' => [], 'deleted_from' => []]);

    $this->firstVariation($product)->save();
    $this->runQueue();
    $this->assertSame(['ACME-0001'], $this->inserted());
    $name = MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME-0001');
    $this->assertSame([$name . ' accounts/1234567/dataSources/7654321'], $this->fakeGoogle()['deleted_from']);
  }

  /**
   * Feeds that do not push on save are left alone.
   */
  public function testOptOut(): void {
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $feed->set('merchant_api', ['push_on_save' => FALSE] + $feed->get('merchant_api'))->save();
    $this->createProduct();
    $this->assertSame(0, $this->container->get('commerce_merchant_feed.change_tracker')->pending('acme_us'));
  }

  /**
   * Throttling keeps the marks for a later attempt.
   */
  public function testThrottlingKeepsMarks(): void {
    $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $this->assertSame(0, $this->container->get('commerce_merchant_feed.change_tracker')->pending('acme_us'), 'Products saved before the feed existed are not marked.');
    $this->setFakeGoogle(['fail' => ['ACME-0002' => ['status' => 503, 'times' => 100]]]);
    $this->createProduct();
    try {
      $this->container->get('commerce_merchant_feed.change_sync')->process('acme_us');
      $this->fail('The sync should ask to be retried.');
    }
    catch (RetryLaterException) {
    }
    $this->assertSame(1, $this->container->get('commerce_merchant_feed.change_tracker')->pending('acme_us'));
    $this->setFakeGoogle(['fail' => []]);
    $this->assertFalse($this->container->get('commerce_merchant_feed.change_sync')->process('acme_us'));
    $this->assertTrue($this->container->get('commerce_merchant_feed.change_sync')->process('acme_us'), 'Done once no marks remain.');
    $this->assertSame(['ACME-0002'], $this->inserted());
    $this->assertSame('1234567', $feed->getMerchantAccountId());
  }

  /**
   * A saved product of a type the feed leaves out is not pushed.
   */
  public function testOtherProductTypesAreNotPushed(): void {
    ProductType::create(['id' => 'gift_card', 'label' => 'Gift card', 'variationType' => 'default'])->save();
    $this->addField('commerce_product', 'gift_card', 'body', 'text_with_summary', 'Body');
    $this->addField('commerce_product', 'gift_card', 'field_brand', 'string', 'Brand');
    $this->addField('commerce_product', 'gift_card', 'field_image', 'image', 'Images', -1);
    $feed = $this->enableMerchantApi($this->createFeed([
      'formats' => [],
      'interval' => 0,
      'product_types' => ['default'],
    ]));
    $gift_card = $this->createProduct(['type' => 'gift_card']);
    $this->createProduct();

    // The gift card would make a complete item for a feed of every type.
    $everything = $this->createFeed(['id' => 'acme_all', 'formats' => []]);
    $this->assertTrue($this->build($everything, $this->firstVariation($gift_card))->isIncluded());

    $this->runQueue();
    $this->assertSame(['ACME-0002'], $this->inserted(), 'Only the product type the feed covers is sent.');
    $result = $this->build($feed, $this->firstVariation($gift_card));
    $this->assertSame(['not_in_feed_scope'], $this->codes($result));
  }

  /**
   * An unexpected error leaves the marks for the next cron run to retry.
   */
  public function testUnexpectedErrorDoesNotStopTheChangeSync(): void {
    $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $this->createProduct();

    // A database error the sync does not expect, such as a deadlock.
    $sync_store = $this->createStub(SyncStore::class);
    $sync_store->method('loadMultiple')->willThrowException(new \RuntimeException('Deadlock found when trying to get lock.'));
    $c = $this->container;
    $broken = new ChangeSync(
      $c->get('database'),
      $c->get('entity_type.manager'),
      $c->get('commerce_merchant_feed.item_builder'),
      $sync_store,
      $c->get('commerce_merchant_feed.runner'),
      $c->get('commerce_merchant_feed.api_client'),
      $c->get('commerce_merchant_feed.credentials_loader'),
      $c->get('commerce_merchant_feed.product_input_mapper'),
      $c->get('commerce_merchant_feed.change_tracker'),
      $c->get('lock'),
      $c->get('datetime.time'),
      $c->get('logger.channel.commerce_merchant_feed'),
    );
    $worker = new FeedChunkWorker([], FeedRunner::QUEUE, [], $c->get('commerce_merchant_feed.runner'), $c->get('queue'), $broken, $c->get('request_stack'), $c->get('logger.channel.commerce_merchant_feed'));
    $queue = $c->get('queue')->get(FeedRunner::QUEUE);
    $item = $queue->claimItem();
    $this->assertIsObject($item);
    // The worker logs the error and returns, so cron deletes the item.
    $worker->processItem($item->data);
    $queue->deleteItem($item);
    $this->assertSame(1, $c->get('commerce_merchant_feed.change_tracker')->pending('acme_us'), 'The mark stays.');

    // The next cron run queues the sync again, and it goes through.
    $this->runQueue();
    $this->assertSame(['ACME-0001'], $this->inserted());
    $this->assertSame(0, $c->get('commerce_merchant_feed.change_tracker')->pending('acme_us'));
  }

}

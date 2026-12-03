<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\RetryLaterException;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\commerce_merchant_feed_test\RecordingPause;
use Drupal\commerce_product\Entity\Product;
use Drupal\key\Entity\Key;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pushes to a local fake of the Merchant API.
 */
#[CoversClass(FeedRunner::class)]
#[CoversClass(MerchantApiClient::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class PushTest extends MerchantFeedKernelTestBase {

  /**
   * The runner.
   */
  protected FeedRunner $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->runner = $this->container->get('commerce_merchant_feed.runner');
  }

  /**
   * Returns the offer IDs inserted since the last reset.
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
   * The first push sends everything; the next sends only what changed.
   */
  public function testIncrementalPush(): void {
    for ($i = 0; $i < 5; $i++) {
      $this->createProduct();
    }
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'batch_size' => 2]));

    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertTrue($summary['success']);
    $this->assertSame(5, $summary['pushed']);
    $this->assertSame(['ACME-0001', 'ACME-0002', 'ACME-0003', 'ACME-0004', 'ACME-0005'], $this->inserted());

    $requests = $this->fakeGoogle()['requests'];
    $this->assertSame('POST', $requests[0]['method']);
    $this->assertSame('https://oauth2.googleapis.com/token', $requests[0]['uri'], 'A token is fetched first.');
    $batch = $requests[1];
    $this->assertSame('https://merchantapi.googleapis.com/batch/products/v1', $batch['uri']);
    $this->assertSame('Bearer ya29.fake-token', $batch['authorization']);
    $this->assertStringContainsString('POST /products/v1/accounts/1234567/productInputs:insert?dataSource=' . rawurlencode('accounts/1234567/dataSources/7654321'), $batch['body']);
    $input = $this->fakeGoogle()['inserted'][0];
    $this->assertSame('en', $input['contentLanguage']);
    $this->assertSame('US', $input['feedLabel']);
    $this->assertSame(['amountMicros' => '19990000', 'currencyCode' => 'USD'], $input['productAttributes']['price']);
    $this->assertSame('IN_STOCK', $input['productAttributes']['availability']);

    // Nothing changed: no inserts at all.
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(0, $summary['pushed']);
    $this->assertSame(5, $summary['unchanged']);
    $this->assertSame([], $this->inserted());

    // One product changes: only its variation is sent.
    $this->resetFake();
    Product::load(3)->set('body', 'Heavier than before.')->save();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(1, $summary['pushed']);
    $this->assertSame(['ACME-0003'], $this->inserted());

    // Forcing sends everything again.
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH, TRUE);
    $this->assertSame(5, $summary['pushed']);
  }

  /**
   * Unpublished, deleted and newly ineligible products are deleted.
   */
  public function testIneligibleProductsAreDeleted(): void {
    $products = [];
    for ($i = 0; $i < 4; $i++) {
      $products[] = $this->createProduct();
    }
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);

    $products[0]->setUnpublished()->save();
    $products[1]->delete();
    $products[2]->set('field_brand', '')->save();
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(3, $summary['deleted']);

    $expected = [];
    foreach (['ACME-0001', 'ACME-0002', 'ACME-0003'] as $sku) {
      $expected[] = MerchantApiClient::productInputName('1234567', 'en', 'US', $sku);
    }
    $deleted = $this->fakeGoogle()['deleted'];
    sort($deleted);
    sort($expected);
    $this->assertSame($expected, $deleted);
    $this->assertSame([
      SyncStore::SYNCED => 1,
    ], $this->container->get('commerce_merchant_feed.sync_store')->counts('acme_us'));
  }

  /**
   * Throttling is retried with backoff; refusals are recorded, not retried.
   */
  public function testRetriesAndRefusals(): void {
    $this->createProduct();
    $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->setFakeGoogle([
      'fail' => [
        'ACME-0001' => ['status' => 429, 'times' => 2],
        'ACME-0002' => ['status' => 400, 'times' => 1],
      ],
    ]);

    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertTrue($summary['success']);
    $this->assertSame(1, $summary['pushed'], 'The throttled item went through on the third attempt.');
    $this->assertSame(1, $summary['failed'], 'The refused item is recorded once.');
    $this->assertCount(2, $this->container->get('state')->get(RecordingPause::STATE), 'Two waits between three attempts.');
    $row = $this->container->get('commerce_merchant_feed.sync_store')->loadMultiple('acme_us', [2])[2];
    $this->assertSame(SyncStore::FAILED, $row->status);
    $this->assertSame('Fake failure for ACME-0002.', $row->message);

    // The refused item is retried on the next push, because its hash was
    // not recorded.
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(['ACME-0002'], $this->inserted());
  }

  /**
   * When throttling outlasts the retry budget, the chunk waits for later.
   */
  public function testPersistentThrottlingHandsOverToTheQueue(): void {
    $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->setFakeGoogle(['fail' => ['ACME-0001' => ['status' => 503, 'times' => 100]]]);
    $state = $this->runner->start($feed, FeedRunner::PIPELINE_PUSH);
    try {
      $this->runner->processChunk('acme_us', FeedRunner::PIPELINE_PUSH, $state->runId);
      $this->fail('The chunk should ask to be retried.');
    }
    catch (RetryLaterException $e) {
      $this->assertGreaterThanOrEqual(60, $e->delay);
    }
    $this->assertSame(0, $this->runner->getState('acme_us', FeedRunner::PIPELINE_PUSH)->lastId, 'The chunk did not advance.');

    // Google recovers; the same chunk now completes.
    $this->setFakeGoogle(['fail' => []]);
    while (!$this->runner->processChunk('acme_us', FeedRunner::PIPELINE_PUSH, $state->runId));
    $this->assertSame(1, $this->runner->getSummary('acme_us', FeedRunner::PIPELINE_PUSH)['pushed']);
  }

  /**
   * Changing the feed label deletes the products under the old name.
   */
  public function testRenamedOffersAreCleanedUp(): void {
    $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $feed->set('feed_label', 'US-WEST')->save();
    $this->resetFake();
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame([
      MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME-0001'),
    ], $this->fakeGoogle()['deleted']);
    $this->assertSame('US-WEST', $this->fakeGoogle()['inserted'][0]['feedLabel']);
  }

  /**
   * Moving a feed to another data source deletes its copies in the old one.
   *
   * Google keeps a product while any data source holds an input for it, so
   * a copy left in the old source would keep the old price and availability
   * in Merchant Center, even after the product leaves the feed.
   */
  public function testDataSourceChangeDeletesTheOldCopies(): void {
    $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $feed->set('merchant_api', ['data_source_id' => '7654322'] + $feed->get('merchant_api'))->save();
    $this->setFakeGoogle(['requests' => [], 'inserted' => [], 'deleted' => [], 'deleted_from' => []]);

    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertTrue($summary['success']);
    $this->assertSame(['ACME-0001'], $this->inserted(), 'The product is sent to the new data source.');
    $name = MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME-0001');
    $this->assertSame([$name . ' accounts/1234567/dataSources/7654321'], $this->fakeGoogle()['deleted_from'], 'Its copy in the old data source is deleted.');
    $this->assertSame([], $this->container->get('commerce_merchant_feed.sync_store')->orphans('acme_us', 10));

    // Nothing is left to delete on the next push.
    $this->setFakeGoogle(['requests' => [], 'inserted' => [], 'deleted' => [], 'deleted_from' => []]);
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame([], $this->fakeGoogle()['deleted_from']);
  }

  /**
   * Purge deletes everything the feed ever pushed.
   */
  public function testPurge(): void {
    for ($i = 0; $i < 3; $i++) {
      $this->createProduct();
    }
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'batch_size' => 2]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PURGE);
    $this->assertSame(3, $summary['deleted']);
    $this->assertCount(3, $this->fakeGoogle()['deleted']);
    $this->assertSame([], $this->container->get('commerce_merchant_feed.sync_store')->counts('acme_us'));
  }

  /**
   * A push without a usable key stops with a clear error.
   */
  public function testMissingKeyAbortsPush(): void {
    $this->createProduct();
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $key = Key::load('acme_service_account');
    $key->setKeyValue('{"type": "authorized_user"}');
    $key->save();
    $this->expectExceptionMessage('not a service account key');
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
  }

  /**
   * Google's verdict is read back page by page and matched to variations.
   */
  public function testGoogleStatus(): void {
    for ($i = 0; $i < 3; $i++) {
      $this->createProduct();
    }
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->setFakeGoogle([
      'page_size' => 2,
      'issues' => [
        'ACME-0002' => [[
          'code' => 'image_too_small',
          'severity' => 'DISAPPROVED',
          'attribute' => 'image_link',
          'description' => 'Image too small',
          'applicableCountries' => ['US'],
        ],
        ],
        'ACME-0003' => [[
          'code' => 'missing_gtin',
          'severity' => 'DEMOTED',
          'attribute' => 'gtin',
          'description' => 'Missing GTIN',
        ],
        ],
      ],
    ]);
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_STATUS);
    $this->assertTrue($summary['success']);
    $this->assertSame(3, $summary['processed'], 'Both pages were read.');
    $this->assertSame(3, $summary['included'], 'Every product matched its variation.');
    $this->assertSame(1, $summary['failed']);
    $this->assertSame(1, $summary['warnings']);

    $sync = $this->container->get('commerce_merchant_feed.sync_store');
    $this->assertSame([
      SyncStore::GOOGLE_APPROVED => 1,
      SyncStore::GOOGLE_DISAPPROVED => 1,
      SyncStore::GOOGLE_LIMITED => 1,
    ], $sync->googleCounts('acme_us'));
    $problems = $sync->googleProblems('acme_us', 10);
    $this->assertSame(2, (int) $problems[0]->variation_id);
    $this->assertSame('disapproved', $problems[0]->google_status);
    $this->assertSame('Image too small', $problems[0]->issues[0]['description']);
    $this->assertSame('US', $problems[0]->issues[0]['countries']);
    $this->assertSame('limited', $problems[1]->google_status);

    // Status reads never touch the validation report.
    $this->assertNotSame($summary['run_id'], $this->runner->getReportRunId('acme_us'));
  }

}

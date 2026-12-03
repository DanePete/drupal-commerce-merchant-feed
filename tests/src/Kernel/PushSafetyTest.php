<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Hook\RequirementsHooks;
use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\Run\ChangeSync;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\PushPolicy;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\commerce_merchant_feed_test\Resolver\TestPriceResolver;
use Drupal\commerce_merchant_feed_test\TestTime;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pushes keep Merchant Center whole: refreshed in time, never wiped by a slip.
 */
#[CoversClass(FeedRunner::class)]
#[CoversClass(PushPolicy::class)]
#[CoversClass(ChangeSync::class)]
#[CoversClass(SyncStore::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class PushSafetyTest extends MerchantFeedKernelTestBase {

  /**
   * The runner.
   */
  protected FeedRunner $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Date formats, for the status report's run dates.
    $this->installConfig(['system']);
    $this->runner = $this->container->get('commerce_merchant_feed.runner');
    TestTime::$offset = 0;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    TestTime::$offset = 0;
    parent::tearDown();
  }

  /**
   * Creates products and a pushing feed, and pushes once.
   *
   * @param int $count
   *   How many products.
   * @param array<string, mixed> $values
   *   Feed values on top of the defaults.
   */
  protected function pushedCatalog(int $count, array $values = []): MerchantFeedInterface {
    for ($i = 0; $i < $count; $i++) {
      $this->createProduct([], [['field_in_stock' => TRUE]]);
    }
    $feed = $this->enableMerchantApi($this->createFeed($values + ['formats' => []]));
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame($count, $summary['pushed']);
    $this->resetFake();
    return $feed;
  }

  /**
   * Clears what the fake recorded.
   */
  protected function resetFake(): void {
    $this->setFakeGoogle(['requests' => [], 'inserted' => [], 'deleted' => []]);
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
   * Returns the problems the status report lists for the feed, as text.
   *
   * @return array{severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, text: string}
   *   The severity and the problems.
   */
  protected function requirement(): array {
    $requirement = $this->container->get(RequirementsHooks::class)->runtime()['commerce_merchant_feed_acme_us'];
    $text = '';
    foreach ($requirement['description']['#items'] ?? [] as $item) {
      $text .= ' ' . strip_tags((string) $item);
    }
    return ['severity' => $requirement['severity'], 'text' => $text];
  }

  /**
   * Unchanged products are sent again before Google expires them at 30 days.
   */
  public function testUnchangedProductsAreRefreshedBeforeExpiry(): void {
    $feed = $this->pushedCatalog(8);

    // Twelve days on, every product is still fresh: nothing is sent.
    TestTime::$offset = 12 * 86400;
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(0, $summary['pushed']);
    $this->assertSame(8, $summary['unchanged']);

    // Refreshes are spread over the week before the 20-day refresh age:
    // on day 16 some, not all, are due.
    TestTime::$offset = 16 * 86400;
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertGreaterThan(0, $summary['pushed']);
    $this->assertLessThan(8, $summary['pushed']);
    $first_wave = $this->inserted();

    // By day 21 every product has been re-sent once, well before day 30.
    TestTime::$offset = 21 * 86400;
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $resent = array_merge($first_wave, $this->inserted());
    sort($resent);
    $this->assertSame([
      'ACME-0001',
      'ACME-0002',
      'ACME-0003',
      'ACME-0004',
      'ACME-0005',
      'ACME-0006',
      'ACME-0007',
      'ACME-0008',
    ], $resent);

    // A shorter refresh age is honored.
    $api = $feed->get('merchant_api');
    $feed->set('merchant_api', ['refresh_days' => 1] + $api)->save();
    TestTime::$offset = 23 * 86400;
    $this->resetFake();
    $this->assertSame(8, $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH)['pushed']);
  }

  /**
   * The status read records Google's expiry and products it no longer lists.
   */
  public function testStatusReadTracksExpiryAndMissingProducts(): void {
    $feed = $this->pushedCatalog(3);
    // Resend everything so the fake Google lists all three again.
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH, TRUE);

    // Google expires ACME-0001 in three days and no longer lists ACME-0003.
    $this->setFakeGoogle([
      'expires' => ['ACME-0001' => gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400)],
      'gone' => ['ACME-0003'],
    ]);
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_STATUS);
    $this->assertTrue($summary['success']);
    $this->assertSame(2, $summary['included'], 'Two products matched.');
    $this->assertSame(1, $summary['excluded'], 'One is no longer listed.');
    $counts = $this->container->get('commerce_merchant_feed.sync_store')->googleCounts('acme_us');
    $this->assertSame(1, $counts[SyncStore::GOOGLE_MISSING]);
    $text = $this->requirement()['text'];
    $this->assertStringContainsString('Google expires 1 pushed product within a week', $text);
    $this->assertStringContainsString('Merchant Center no longer lists 1 pushed product', $text);

    // The next push sends the missing product again, though it is unchanged.
    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(['ACME-0003'], $this->inserted());
    $this->assertSame(2, $summary['unchanged']);
  }

  /**
   * A product pushed while a status read runs is not called missing.
   *
   * Cron starts the push and the status read together, and the queue
   * interleaves their chunks; Google lists a new product only once it has
   * processed it, so it is not on pages read before.
   */
  public function testProductPushedDuringStatusReadIsNotMissing(): void {
    $feed = $this->pushedCatalog(2);
    // Resend everything so the fake Google lists both.
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH, TRUE);
    $status = $this->runner->start($feed, FeedRunner::PIPELINE_STATUS);

    // A minute later a new product is pushed; Google has not listed it yet.
    TestTime::$offset = 60;
    $this->createProduct();
    $this->setFakeGoogle(['gone' => ['ACME-0003']]);
    $this->assertSame(1, $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH)['pushed']);

    while (!$this->runner->processChunk('acme_us', FeedRunner::PIPELINE_STATUS, $status->runId)) {
      // Pages until the read completes.
    }
    $this->assertSame(0, $this->runner->getSummary('acme_us', FeedRunner::PIPELINE_STATUS)['excluded'], 'No product counts as no longer listed.');
    $this->assertArrayNotHasKey(SyncStore::GOOGLE_MISSING, $this->container->get('commerce_merchant_feed.sync_store')->googleCounts('acme_us'));
    $this->assertStringNotContainsString('no longer lists', $this->requirement()['text']);
  }

  /**
   * Without a status read, expiry is estimated from the last send.
   */
  public function testExpiryIsEstimatedFromTheLastSend(): void {
    $this->pushedCatalog(2, ['interval' => 0]);
    $this->assertStringNotContainsString('expires', $this->requirement()['text']);
    // Pushes stopped running: 25 days on, both expire within the week.
    TestTime::$offset = 25 * 86400;
    $this->assertStringContainsString('Google expires 2 pushed products within a week', $this->requirement()['text']);
  }

  /**
   * Anonymous users losing "View products" does not wipe Merchant Center.
   */
  public function testPermissionSlipDoesNotDeleteTheCatalog(): void {
    $feed = $this->pushedCatalog(6);
    Role::load(AnonymousUserSession::ANONYMOUS_ROLE)->revokePermission('view commerce_product')->save();

    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertFalse($summary['success']);
    $this->assertSame('Refused to delete 6 of 6 products from Merchant Center: the limit is 3 per run. Most frequent reasons this run: access_denied (6). Fix the cause, or push again allowing mass deletion.', $summary['error']);
    $this->assertSame([], $this->fakeGoogle()['deleted'], 'Nothing was deleted.');
    $this->assertSame(6, $this->container->get('commerce_merchant_feed.sync_store')->count('acme_us'));
    // The report shows why, and the status report raises an error.
    $this->assertSame(6, $this->container->get('commerce_merchant_feed.issue_store')->counts('acme_us', (string) $this->runner->getReportRunId('acme_us'))['error_items']);
    $requirement = $this->requirement();
    $this->assertSame(RequirementSeverity::Error, $requirement['severity']);
    $this->assertStringContainsString('Refused to delete 6 of 6 products', $requirement['text']);

    // An admin who confirms deletes them.
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH, FALSE, NULL, NULL, TRUE);
    $this->assertTrue($summary['success']);
    $this->assertSame(6, $summary['deleted']);
    $this->assertCount(6, $this->fakeGoogle()['deleted']);
  }

  /**
   * A stock mapping mistake that turns every item invalid is refused too.
   */
  public function testStockMappingMistakeDoesNotDeleteTheCatalog(): void {
    $feed = $this->pushedCatalog(6, [
      'availability' => [
        'plugin' => 'field',
        'configuration' => ['field_name' => 'field_in_stock', 'value_map' => [], 'fallback' => 'out_of_stock'],
      ],
    ]);
    // "Preorder" for in-stock values, with no availability date: every item
    // becomes an error.
    $feed->set('availability', [
      'plugin' => 'field',
      'configuration' => [
        'field_name' => 'field_in_stock',
        'value_map' => [['value' => '1', 'availability' => 'preorder']],
        'fallback' => 'out_of_stock',
      ],
    ])->save();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertFalse($summary['success']);
    $this->assertStringContainsString('missing_availability_date (6)', $summary['error']);
    $this->assertSame([], $this->fakeGoogle()['deleted']);
  }

  /**
   * A few products leaving the catalog are deleted as usual.
   */
  public function testOrdinaryDeletionsGoThrough(): void {
    $feed = $this->pushedCatalog(6);
    ProductVariation::load(2)->setUnpublished()->save();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertTrue($summary['success']);
    $this->assertSame(1, $summary['deleted']);

    // Ten percent of a large catalog would be allowed; 100 % lifts the limit.
    $this->assertSame(100, $feed->getDeletionLimit(1000));
    $feed->set('merchant_api', ['max_delete_percent' => 100] + $feed->get('merchant_api'))->save();
    $this->assertSame(PHP_INT_MAX, $feed->getDeletionLimit(6));
  }

  /**
   * A price source that fails keeps the product in Merchant Center.
   */
  public function testFailingPriceSourceKeepsTheProduct(): void {
    $feed = $this->pushedCatalog(3);
    \Drupal::state()->set(TestPriceResolver::STATE, 'fail_sku');
    \Drupal::state()->set(TestPriceResolver::FAIL_SKU, 'ACME-0002');
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertTrue($summary['success']);
    $this->assertSame(1, $summary['excluded']);
    $this->assertSame([], $this->fakeGoogle()['deleted'], 'The product Google has stays.');
    $this->assertSame(3, $this->container->get('commerce_merchant_feed.sync_store')->count('acme_us'));
  }

  /**
   * A product whose old name could not be deleted is retried, not orphaned.
   */
  public function testRenamedProductIsDeletedLater(): void {
    $feed = $this->pushedCatalog(2);
    $old_name = MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME-0001');
    $old_path = '/products/v1/' . $old_name;
    // The delete fails twice: at the rename, and at the same push's sweep,
    // which retries products left under old names.
    $this->setFakeGoogle(['fail' => [$old_path => ['status' => 400, 'times' => 2]]]);

    // A new SKU means a new offer ID, so a new product input name.
    ProductVariation::load(1)->setSku('ACME-0001-B')->save();
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(['ACME-0001-B'], $this->inserted());
    $this->assertSame([], $this->fakeGoogle()['deleted']);
    $this->assertArrayHasKey($old_name, $this->container->get('commerce_merchant_feed.sync_store')->orphans('acme_us', 10));

    $this->resetFake();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(1, $summary['deleted']);
    $this->assertSame([$old_name], $this->fakeGoogle()['deleted']);
    $this->assertSame([], $this->container->get('commerce_merchant_feed.sync_store')->orphans('acme_us', 10));
  }

  /**
   * One variation leaving the feed keeps an offer another variation shares.
   *
   * Google strips spaces around an offer ID and collapses runs of them, so
   * SKUs that differ only in spacing are one product in Merchant Center.
   * Deleting it for the variation that left would take down the other.
   */
  public function testSharedOfferIdIsKeptWhileInUse(): void {
    $this->createProduct([], [['sku' => 'ACME 1']]);
    $this->createProduct([], [['sku' => 'ACME  1']]);
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->resetFake();
    $name = MerchantApiClient::productInputName('1234567', 'en', 'US', 'ACME 1');
    // Since 1.0.2 only the first variation is pushed; versions before
    // pushed both, and left a row for each.
    $sync_store = $this->container->get('commerce_merchant_feed.sync_store');
    $sync_store->save('acme_us', 2, $name, $feed->getDataSourceName(), 'pushed-by-1.0.1', SyncStore::SYNCED, '', '', time());

    // The first leaves the catalog: neither the change sync nor the full
    // push deletes the offer the second still holds.
    ProductVariation::load(1)->setUnpublished()->save();
    $this->drainChangeSync();
    $this->assertSame([], $this->fakeGoogle()['deleted'], 'The change sync kept the shared offer.');
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertTrue($summary['success']);
    $this->assertSame([], $this->fakeGoogle()['deleted'], 'The full push kept the shared offer.');

    // Once neither holds it, it goes.
    ProductVariation::load(2)->setUnpublished()->save();
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame([$name], $this->fakeGoogle()['deleted']);
    $this->assertSame(0, $this->container->get('commerce_merchant_feed.sync_store')->count('acme_us'));
  }

  /**
   * Of two variations with one offer ID, only the first is pushed.
   *
   * The lowest variation ID keeps the offer, so the choice is the same on
   * every run; the other is left out with duplicate_id, never sent.
   */
  public function testDuplicateOfferIdIsPushedOnce(): void {
    $this->createProduct([], [['sku' => 'ACME 1']]);
    $this->createProduct([], [['sku' => ' ACME  1']]);
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'batch_size' => 1]));
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(1, $summary['pushed']);
    $this->assertSame(1, $summary['excluded']);
    $this->assertSame(['ACME 1'], $this->inserted());
    $this->assertStringEndsWith('?v=1', $this->fakeGoogle()['inserted'][0]['productAttributes']['link']);
    $this->assertSame(1, $this->container->get('commerce_merchant_feed.sync_store')->count('acme_us'));
    $codes = array_column($this->container->get('commerce_merchant_feed.issue_store')->summary('acme_us', (string) $this->runner->getReportRunId('acme_us')), 'code');
    $this->assertContains('duplicate_id', $codes);

    // The next run decides the same way and sends nothing.
    $this->resetFake();
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame([], $this->inserted());
    $this->assertSame([], $this->fakeGoogle()['deleted']);
  }

  /**
   * A saved variation whose offer ID another variation holds is not pushed.
   */
  public function testChangeSyncSkipsDuplicateOfferIds(): void {
    $this->createProduct([], [['sku' => 'ACME 1']]);
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => [], 'interval' => 0]));
    $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->container->get('commerce_merchant_feed.change_tracker')->deleteFeed('acme_us');
    $this->resetFake();

    // A later variation with the same offer ID is saved.
    $this->createProduct([], [['sku' => 'ACME  1']]);
    $this->drainChangeSync();
    $this->assertSame([], $this->inserted(), 'The offer stays with the first variation.');

    // Two new ones saved together: the lower ID wins.
    $this->createProduct([], [['sku' => 'ACME 2']]);
    $this->createProduct([], [['sku' => 'ACME   2']]);
    $this->drainChangeSync();
    $this->assertSame(['ACME 2'], $this->inserted());
    $this->assertStringEndsWith('?v=3', $this->fakeGoogle()['inserted'][0]['productAttributes']['link']);
    $this->assertSame(2, $this->container->get('commerce_merchant_feed.sync_store')->count('acme_us'));
  }

  /**
   * A stock-only change reaches the API: availability is part of the payload.
   */
  public function testStockChangeIsPushed(): void {
    $feed = $this->pushedCatalog(2, [
      'availability' => [
        'plugin' => 'field',
        'configuration' => ['field_name' => 'field_in_stock', 'value_map' => [], 'fallback' => 'out_of_stock'],
      ],
    ]);
    ProductVariation::load(2)->set('field_in_stock', FALSE)->save();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH);
    $this->assertSame(1, $summary['pushed']);
    $this->assertSame(['ACME-0002'], $this->inserted());
    $this->assertSame('OUT_OF_STOCK', $this->fakeGoogle()['inserted'][0]['productAttributes']['availability']);
  }

  /**
   * Saves that empty the catalog do not delete it through the change sync.
   */
  public function testChangeSyncRespectsTheDeletionLimit(): void {
    $this->pushedCatalog(6);
    Role::load(AnonymousUserSession::ANONYMOUS_ROLE)->revokePermission('view commerce_product')->save();
    foreach (ProductVariation::loadMultiple() as $variation) {
      $variation->save();
    }
    $sync = $this->container->get('commerce_merchant_feed.change_sync');
    while (!$sync->process('acme_us')) {
      // Batches until the marks are gone.
    }
    $this->assertSame([], $this->fakeGoogle()['deleted']);
    $this->assertSame(6, $this->container->get('commerce_merchant_feed.sync_store')->count('acme_us'));
  }

  /**
   * Runs the change sync's batches until no marks remain.
   */
  protected function drainChangeSync(): void {
    $sync = $this->container->get('commerce_merchant_feed.change_sync');
    while (!$sync->process('acme_us')) {
      // Batches until the marks are gone.
    }
  }

  /**
   * The change sync's deletion limit holds across batches, not per batch.
   *
   * An import that unpublishes the catalog marks every variation; in batches
   * smaller than the limit, each batch alone would look harmless.
   */
  public function testChangeSyncDeletionLimitSpansBatches(): void {
    $feed = $this->pushedCatalog(6, ['batch_size' => 2]);
    $sync_store = $this->container->get('commerce_merchant_feed.sync_store');

    // Two products leave the catalog: within the limit of 3, so deleted.
    foreach (ProductVariation::loadMultiple([1, 2]) as $variation) {
      $variation->setUnpublished()->save();
    }
    $this->drainChangeSync();
    $this->assertCount(2, $this->fakeGoogle()['deleted']);

    // The other four follow, two per batch: the limit is already spent.
    foreach (ProductVariation::loadMultiple([3, 4, 5, 6]) as $variation) {
      $variation->setUnpublished()->save();
    }
    $this->drainChangeSync();
    $this->assertCount(2, $this->fakeGoogle()['deleted'], 'No more than the deletion limit between full pushes.');
    $this->assertSame(4, $sync_store->count('acme_us'));
    $this->assertSame(2, $this->runner->getChangeDeletions('acme_us'));

    // A full push sees the rest and refuses the same way, until an admin
    // allows it; after that the change sync's allowance starts over.
    $this->assertFalse($this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH)['success']);
    $this->assertSame(2, $this->runner->getChangeDeletions('acme_us'), 'A refused push leaves the allowance spent.');
    $this->assertTrue($this->runner->runNow($feed, FeedRunner::PIPELINE_PUSH, FALSE, NULL, NULL, TRUE)['success']);
    $this->assertSame(0, $sync_store->count('acme_us'));
    $this->assertSame(0, $this->runner->getChangeDeletions('acme_us'));
  }

}

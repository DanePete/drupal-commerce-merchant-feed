<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\GoogleXml;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed_test\EventSubscriber\TestFeedSubscriber;
use Drupal\commerce_merchant_feed_test\Resolver\TestPriceResolver;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\Product;
use Drupal\Core\Queue\DelayedRequeueException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Generates feed files from real products, in chunks and through the queue.
 */
#[CoversClass(FeedRunner::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class GenerationTest extends MerchantFeedKernelTestBase {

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
   * Creates single-variation products.
   */
  protected function createProducts(int $count): void {
    for ($i = 0; $i < $count; $i++) {
      $this->createProduct();
    }
  }

  /**
   * Reads a published feed file.
   */
  protected function file(string $name): string {
    $contents = file_get_contents('public://commerce_merchant_feed/acme_us/' . $name);
    $this->assertIsString($contents);
    return $contents;
  }

  /**
   * Every format is written completely across many small chunks.
   */
  public function testGenerateAllFormatsInChunks(): void {
    $this->createProducts(23);
    // One product the feed must leave out, and one in an excluded state.
    $this->createProduct(['field_brand' => '']);
    $this->createProduct(['status' => FALSE]);
    $feed = $this->createFeed(['batch_size' => 5]);

    $chunks = 0;
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE, FALSE, function () use (&$chunks): void {
      $chunks++;
    });
    $this->assertTrue($summary['success']);
    $this->assertSame(24, $summary['processed'], 'Unpublished products are not even candidates.');
    $this->assertSame(23, $summary['included']);
    $this->assertSame(1, $summary['excluded']);
    $this->assertSame(5, $chunks, '24 candidates in chunks of 5 take five chunks.');

    $xml = new \DOMDocument();
    $this->assertTrue($xml->loadXML($this->file('google.xml')), 'The XML feed is well-formed.');
    $xpath = new \DOMXPath($xml);
    $xpath->registerNamespace('g', GoogleXml::NAMESPACE_URI);
    $this->assertSame(23, $xpath->query('/rss/channel/item')->length);
    $this->assertSame('ACME-0001', $xpath->evaluate('string(/rss/channel/item[1]/g:id)'));
    $this->assertSame('19.99 USD', $xpath->evaluate('string(/rss/channel/item[1]/g:price)'));
    $this->assertSame('Acme US', $xpath->evaluate('string(/rss/channel/title)'));

    $tsv = array_filter(explode("\n", $this->file('google.tsv')));
    $this->assertCount(24, $tsv, 'A header row and one row per item.');
    $this->assertStringStartsWith("id\ttitle\tdescription\tlink\timage_link", $tsv[0]);

    $lines = array_filter(explode("\n", $this->file('openai.jsonl')));
    $this->assertCount(23, $lines);
    $record = json_decode($lines[0], TRUE);
    $this->assertSame('ACME-0001', $record['item_id']);
    $this->assertSame('Acme Anvils', $record['seller_name']);
    $this->assertSame(['US'], $record['target_countries']);

    $this->assertSame([], glob($this->container->get('file_system')->realpath('public://commerce_merchant_feed/acme_us') . '/.*.part'), 'No temporary files remain.');

    $issues = $this->container->get('commerce_merchant_feed.issue_store');
    $run_id = $this->runner->getReportRunId('acme_us');
    $counts = $issues->counts('acme_us', $run_id);
    $this->assertSame(1, $counts['error_items']);
    // Every product lacks GTIN and MPN, but the one left out was not sent.
    $this->assertSame(23, $counts['warning_items'], 'Only included products count as sent with warnings.');
  }

  /**
   * An item OpenAI would reject is left out of its file only.
   */
  public function testFormatRequirements(): void {
    $this->createProduct();
    // No brand, GTIN or MPN: Google takes identifier_exists "no" instead.
    $this->createProduct(['field_brand' => '']);
    $feed = $this->createFeed();
    $feed->set('mapping', ['identifier_exists' => ['source' => 'computed:auto']] + $feed->getMapping())->save();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertSame(2, $summary['included']);
    $this->assertSame(2, substr_count($this->file('google.xml'), '<item>'));
    $this->assertCount(1, array_filter(explode("\n", $this->file('openai.jsonl'))), 'OpenAI requires a brand.');
    $issues = $this->container->get('commerce_merchant_feed.issue_store')->summary('acme_us', (string) $this->runner->getReportRunId('acme_us'));
    $this->assertContains('format_missing_brand', array_column($issues, 'code'));
  }

  /**
   * A module's malformed attribute is reported whatever its name.
   *
   * The report keeps attribute names in a short ASCII column. A long,
   * non-ASCII or invalid UTF-8 name from a subscriber must not stop the run
   * on databases that enforce column types (MySQL in strict mode,
   * PostgreSQL).
   */
  public function testOddCustomAttributeNamesAreReported(): void {
    $this->createProduct();
    $long = 'acme_' . str_repeat('very_long_', 7) . 'name';
    // cspell:ignore größe
    $this->container->get('state')->set(TestFeedSubscriber::ALTER, [
      $long => ['nested' => 'not text'],
      'größe' => ['nested' => 'not text'],
      "bad_\xFF_bytes" => ['nested' => 'not text'],
    ]);
    $summary = $this->runner->runNow($this->createFeed(), FeedRunner::PIPELINE_GENERATE);
    $this->assertTrue($summary['success'], (string) $summary['error']);
    $this->assertSame(1, $summary['included']);
    $issues = array_filter(
      $this->container->get('commerce_merchant_feed.issue_store')->summary('acme_us', (string) $this->runner->getReportRunId('acme_us')),
      static fn (array $group): bool => $group['code'] === 'invalid_custom_attribute',
    );
    $this->assertCount(3, $issues);
    foreach ($issues as $group) {
      $this->assertLessThanOrEqual(64, strlen($group['attribute']));
      $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $group['attribute']);
    }
  }

  /**
   * Of two variations with one item ID, only the first is written.
   *
   * Google trims item IDs and collapses runs of spaces, so these SKUs are
   * one product to it. The lowest variation ID keeps the ID, even when the
   * two are in different chunks; the report names the other variation.
   */
  public function testDuplicateItemIdIsWrittenOnce(): void {
    $this->createProduct([], [['sku' => 'ACME 1']]);
    $this->createProduct();
    $this->createProduct([], [['sku' => "ACME\t 1"]]);
    $feed = $this->createFeed(['batch_size' => 1]);
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertSame(2, $summary['included']);
    $this->assertSame(1, $summary['excluded']);
    $xml = $this->file('google.xml');
    $this->assertSame(1, substr_count($xml, '<g:id>ACME 1</g:id>'));
    $this->assertStringContainsString('?v=1</g:link>', $xml);
    $this->assertStringNotContainsString('?v=3</g:link>', $xml);
    $this->assertSame(1, substr_count($this->file('google.tsv'), "ACME 1\t"));
    $this->assertSame(1, substr_count($this->file('openai.jsonl'), '"item_id":"ACME 1"'));

    $rows = $this->container->get('commerce_merchant_feed.issue_store')->page('acme_us', (string) $this->runner->getReportRunId('acme_us'), ['code' => 'duplicate_id'], 0);
    $this->assertCount(1, $rows);
    $this->assertSame(3, (int) $rows[0]->variation_id);
    $this->assertSame('error', $rows[0]->severity);
    $text = (string) $rows[0]->text;
    $this->assertStringContainsString('ACME 1', $text);
    $this->assertStringContainsString('/product/1/edit', $text, 'The report links to the variation that keeps the ID.');
  }

  /**
   * An empty catalog still produces valid, empty files.
   */
  public function testEmptyCatalog(): void {
    $feed = $this->createFeed();
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertTrue($summary['success']);
    $this->assertSame(0, $summary['processed']);
    $xml = new \DOMDocument();
    $this->assertTrue($xml->loadXML($this->file('google.xml')));
    $this->assertSame(0, $xml->getElementsByTagName('item')->length);
    $this->assertSame(1, substr_count($this->file('google.tsv'), "\n"), 'Only the header row.');
    $this->assertSame('', $this->file('openai.jsonl'));
  }

  /**
   * A run in progress never changes the published file.
   */
  public function testPublishedFileIsReplacedAtomically(): void {
    $this->createProducts(6);
    $feed = $this->createFeed(['batch_size' => 2, 'formats' => ['google_xml']]);
    $this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $first = $this->file('google.xml');

    $product = Product::load(1);
    $product->set('body', 'Now with a renamed stand.')->save();

    $state = $this->runner->start($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertFalse($this->runner->processChunk('acme_us', FeedRunner::PIPELINE_GENERATE, $state->runId));
    $this->assertSame($first, $this->file('google.xml'), 'Mid-run, the old complete file is still served.');
    $this->assertFileExists(reset($this->runner->getState('acme_us', FeedRunner::PIPELINE_GENERATE)->files));

    while (!$this->runner->processChunk('acme_us', FeedRunner::PIPELINE_GENERATE, $state->runId));
    $second = $this->file('google.xml');
    $this->assertNotSame($first, $second);
    $this->assertStringContainsString('Now with a renamed stand.', $second);
    $this->assertStringEndsWith("</channel>\n</rss>\n", $second);
  }

  /**
   * Starting a new run supersedes the old one, whose chunks then stop.
   */
  public function testNewRunSupersedesOldRun(): void {
    $this->createProducts(4);
    $feed = $this->createFeed(['batch_size' => 1, 'formats' => ['google_xml']]);
    $old = $this->runner->start($feed, FeedRunner::PIPELINE_GENERATE);
    $this->runner->processChunk('acme_us', FeedRunner::PIPELINE_GENERATE, $old->runId);
    $old_file = reset($this->runner->getState('acme_us', FeedRunner::PIPELINE_GENERATE)->files);

    $new = $this->runner->start($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertFileDoesNotExist($old_file, 'The superseded run lost its temporary file.');
    $this->assertTrue($this->runner->processChunk('acme_us', FeedRunner::PIPELINE_GENERATE, $old->runId), 'A stale chunk ends at once.');
    $this->assertSame($new->runId, $this->runner->getState('acme_us', FeedRunner::PIPELINE_GENERATE)->runId);
  }

  /**
   * Disabling or deleting a feed mid-run aborts cleanly.
   */
  public function testDisabledFeedAbortsRun(): void {
    $this->createProducts(3);
    $feed = $this->createFeed(['batch_size' => 1, 'formats' => ['google_xml']]);
    $state = $this->runner->start($feed, FeedRunner::PIPELINE_GENERATE);
    $feed->disable()->save();
    $this->assertTrue($this->runner->processChunk('acme_us', FeedRunner::PIPELINE_GENERATE, $state->runId));
    $summary = $this->runner->getSummary('acme_us', FeedRunner::PIPELINE_GENERATE);
    $this->assertFalse($summary['success']);
    $this->assertNull($this->runner->getState('acme_us', FeedRunner::PIPELINE_GENERATE));
    $this->assertFileDoesNotExist('public://commerce_merchant_feed/acme_us/google.xml');
  }

  /**
   * Cron starts due runs and the queue works them to the end.
   */
  public function testCronAndQueue(): void {
    $this->createProducts(7);
    $this->createFeed(['batch_size' => 3, 'formats' => ['google_xml']]);
    $this->container->get('cron')->run();
    $this->assertFileExists('public://commerce_merchant_feed/acme_us/google.xml');
    $summary = $this->runner->getSummary('acme_us', FeedRunner::PIPELINE_GENERATE);
    $this->assertTrue($summary['success']);
    $this->assertSame(7, $summary['included']);
    $this->assertSame(0, $this->container->get('queue')->get(FeedRunner::QUEUE)->numberOfItems());

    // Not due again until the interval has passed.
    $finished = $summary['finished'];
    $this->container->get('cron')->run();
    $this->assertSame($finished, $this->runner->getSummary('acme_us', FeedRunner::PIPELINE_GENERATE)['finished']);
  }

  /**
   * A feed whose store is gone records a failure instead of erroring.
   */
  public function testBrokenFeedFailsClearly(): void {
    $feed = $this->createFeed(['store' => '00000000-0000-4000-8000-000000000000']);
    try {
      $this->runner->start($feed, FeedRunner::PIPELINE_GENERATE);
      $this->fail('The run should not start.');
    }
    catch (FeedConfigurationException $e) {
      $this->assertStringContainsString('store', $e->getMessage());
    }
    $this->container->get('cron')->run();
    $summary = $this->runner->getSummary('acme_us', FeedRunner::PIPELINE_GENERATE);
    $this->assertFalse($summary['success'], 'Cron recorded the failure, so it waits an interval before retrying.');
  }

  /**
   * The queue worker turns a retry request into a delayed requeue.
   */
  public function testQueueWorkerDelaysOnRetryLater(): void {
    $this->createProducts(1);
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => []]));
    $this->setFakeGoogle(['fail' => ['ACME-0001' => ['status' => 503, 'times' => 100]]]);
    $state = $this->runner->start($feed, FeedRunner::PIPELINE_PUSH);
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(FeedRunner::QUEUE);
    $this->expectException(DelayedRequeueException::class);
    $worker->processItem(['feed' => 'acme_us', 'pipeline' => FeedRunner::PIPELINE_PUSH, 'run_id' => $state->runId]);
  }

  /**
   * An outage never publishes a file that empties Merchant Center.
   *
   * Merchant Center drops every product missing from the latest fetch, so a
   * price service down for the whole run must not replace the published
   * file with an empty one. The deletion limit applies, as for pushes.
   */
  public function testOutageDoesNotPublishAnEmptiedFile(): void {
    $this->createProducts(6);
    $feed = $this->createFeed(['formats' => ['google_xml', 'openai_jsonl']]);
    $this->assertTrue($this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE)['success']);
    $first = $this->file('google.xml');
    $this->assertSame(6, substr_count($first, '<item>'));

    // The price service is down for the whole run.
    \Drupal::state()->set(TestPriceResolver::STATE, 'fail_all');
    $summary = $this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertFalse($summary['success']);
    $this->assertSame(6, $summary['excluded']);
    $this->assertSame('Refused to publish feed files that leave out 6 of the 6 products published last time: the limit is 3 per run. Most frequent reasons this run: price_unavailable (6). Fix the cause, or generate again allowing mass deletion.', $summary['error']);
    $this->assertSame($first, $this->file('google.xml'), 'The last complete file is still served.');
    $this->assertCount(6, array_filter(explode("\n", $this->file('openai.jsonl'))));
    $this->assertSame([], glob($this->container->get('file_system')->realpath('public://commerce_merchant_feed/acme_us') . '/.*.part'), 'No temporary files remain.');

    // Back to normal: one product leaving is published as usual, and the
    // refused run did not lower the count the next run is compared with.
    \Drupal::state()->set(TestPriceResolver::STATE, '');
    ProductVariation::load(2)->setUnpublished()->save();
    $this->assertTrue($this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE)['success']);
    $this->assertSame(5, substr_count($this->file('google.xml'), '<item>'));

    // An admin who confirms publishes a file that leaves out more.
    foreach (ProductVariation::loadMultiple([3, 4, 5, 6]) as $variation) {
      $variation->setUnpublished()->save();
    }
    $this->assertFalse($this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE)['success']);
    $this->assertSame(5, substr_count($this->file('google.xml'), '<item>'));
    $this->assertTrue($this->runner->runNow($feed, FeedRunner::PIPELINE_GENERATE, FALSE, NULL, NULL, TRUE)['success']);
    $this->assertSame(1, substr_count($this->file('google.xml'), '<item>'));
  }

}

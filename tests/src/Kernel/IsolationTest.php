<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Plugin\QueueWorker\FeedChunkWorker;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed_test\EventSubscriber\TestFeedSubscriber;
use Drupal\commerce_merchant_feed_test\Resolver\TestPriceResolver;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Session\UserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * One broken variation costs one item, never the run, the file or cron.
 */
#[CoversClass(FeedRunner::class)]
#[CoversClass(FeedChunkWorker::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class IsolationTest extends MerchantFeedKernelTestBase {

  /**
   * Returns the item IDs in the published XML feed.
   *
   * @return string[]
   *   The IDs.
   */
  protected function publishedIds(): array {
    $xml = new \DOMDocument();
    $this->assertTrue($xml->loadXML((string) file_get_contents('public://commerce_merchant_feed/acme_us/google.xml')));
    $xpath = new \DOMXPath($xml);
    $xpath->registerNamespace('g', 'http://base.google.com/ns/1.0');
    $ids = [];
    foreach ($xpath->query('//item/g:id') as $node) {
      $ids[] = $node->textContent;
    }
    return $ids;
  }

  /**
   * A price resolver that throws for one variation leaves only it out.
   */
  public function testThrowingPriceResolver(): void {
    for ($i = 0; $i < 3; $i++) {
      $this->createProduct();
    }
    \Drupal::state()->set(TestPriceResolver::STATE, 'fail_sku');
    \Drupal::state()->set(TestPriceResolver::FAIL_SKU, 'ACME-0002');
    $summary = $this->container->get('commerce_merchant_feed.runner')->runNow($this->createFeed(['batch_size' => 1]), FeedRunner::PIPELINE_GENERATE);
    $this->assertTrue($summary['success']);
    $this->assertSame(2, $summary['included']);
    $this->assertSame(1, $summary['excluded']);
    $this->assertSame(['ACME-0001', 'ACME-0003'], $this->publishedIds(), 'The file is still regenerated.');
    $issues = $this->container->get('commerce_merchant_feed.issue_store')->summary('acme_us', (string) $this->container->get('commerce_merchant_feed.runner')->getReportRunId('acme_us'));
    $this->assertContains('price_unavailable', array_column($issues, 'code'));
  }

  /**
   * A PHP \Error in a subscriber is contained too, through cron.
   */
  public function testErrorInSubscriberThroughCron(): void {
    for ($i = 0; $i < 3; $i++) {
      $this->createProduct();
    }
    \Drupal::state()->set(TestFeedSubscriber::ERROR_SKU, 'ACME-0003');
    $feed = $this->createFeed(['batch_size' => 2]);
    $runner = $this->container->get('commerce_merchant_feed.runner');
    $runner->enqueue($feed, FeedRunner::PIPELINE_GENERATE);
    // Cron runs the queue; an escaping \Error would abort cron itself.
    for ($i = 0; $i < 5 && $runner->getState('acme_us', FeedRunner::PIPELINE_GENERATE) !== NULL; $i++) {
      $this->assertTrue($this->container->get('cron')->run());
    }
    $summary = $runner->getSummary('acme_us', FeedRunner::PIPELINE_GENERATE);
    $this->assertTrue($summary['success']);
    $this->assertSame(['ACME-0001', 'ACME-0002'], $this->publishedIds());
    $counts = $this->container->get('commerce_merchant_feed.issue_store')->summary('acme_us', (string) $runner->getReportRunId('acme_us'));
    $this->assertContains('build_failed', array_column($counts, 'code'));
  }

  /**
   * Queue work waits while the process serves a logged-in visitor.
   *
   * A resolver that remembers prices per variation (an ERP client's memo)
   * may still hold the visitor's prices from rendering the page; automated
   * cron runs at the end of that request. The worker defers instead.
   */
  public function testQueueWorkWaitsOutLoggedInRequests(): void {
    $variation = $this->firstVariation($this->createProduct());
    $feed = $this->createFeed();
    // A dealer's page view fills the resolver's memo with the dealer price.
    \Drupal::state()->set(TestPriceResolver::STATE, 'memo');
    $dealer = new Context(new UserSession(['uid' => 5, 'roles' => ['authenticated']]), $this->store);
    $this->assertSame('18.99', $this->container->get('commerce_price.chain_price_resolver')->resolve($variation, '1', $dealer)->getNumber());

    $state = $this->container->get('commerce_merchant_feed.runner')->start($feed, FeedRunner::PIPELINE_GENERATE);
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(FeedRunner::QUEUE);
    $item = ['feed' => 'acme_us', 'pipeline' => FeedRunner::PIPELINE_GENERATE, 'run_id' => $state->runId];

    $session = $this->container->get('request_stack')->getMainRequest()->getSession();
    $session->set('uid', 5);
    try {
      $worker->processItem($item);
      $this->fail('The worker waits in a logged-in request.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertSame(FeedChunkWorker::LOGGED_IN_DELAY, $e->getDelay());
    }
    $this->assertSame(0, $this->container->get('commerce_merchant_feed.runner')->getState('acme_us', FeedRunner::PIPELINE_GENERATE)->processed, 'Nothing was built, so the memoized dealer price was not published.');

    // Later, cron in an anonymous request (a fresh process, so no memo).
    \Drupal::state()->set(TestPriceResolver::STATE, '');
    $session->remove('uid');
    $worker->processItem($item);
    $this->assertSame(1, $this->container->get('commerce_merchant_feed.runner')->getState('acme_us', FeedRunner::PIPELINE_GENERATE)->processed);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\RunState;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards constant memory, and measures throughput at scale on request.
 *
 * The measurement runs only when CMF_SCALE_VARIATIONS is set, because
 * creating tens of thousands of products takes minutes:
 *
 * @code
 * CMF_SCALE_VARIATIONS=20000 vendor/bin/phpunit -c web/core \
 *   --filter testThroughput web/modules/contrib/commerce_merchant_feed/tests/src/Kernel/ScaleTest.php
 * @endcode
 */
#[CoversClass(FeedRunner::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class ScaleTest extends MerchantFeedKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Kernel tests keep files in memory (vfsStream), which would count every
   * byte written to the feed files as memory the run holds. Sites write to
   * disk, so this test does too. The parent's tearDown() removes the
   * directory.
   */
  protected function setUpFilesystem(): void {
    mkdir($this->siteDirectory . '/files/config/sync', 0775, TRUE);
    $this->setSetting('file_public_path', $this->siteDirectory . '/files');
    $this->setSetting('config_sync_directory', $this->siteDirectory . '/files/config/sync');
  }

  /**
   * Creates products quickly: one variation each, no image files.
   */
  protected function createMany(int $count): void {
    for ($i = 1; $i <= $count; $i++) {
      $variation = ProductVariation::create([
        'type' => 'default',
        'sku' => sprintf('SCALE-%06d', $i),
        'price' => new Price((string) (10 + $i % 90) . '.99', 'USD'),
        'field_gtin' => '',
        'status' => TRUE,
      ]);
      $variation->save();
      Product::create([
        'type' => 'default',
        'title' => 'Acme part ' . $i,
        'body' => ['value' => '<p>Made-up part number ' . $i . ', for scale tests.</p>', 'format' => 'plain_text'],
        'stores' => [$this->store],
        'variations' => [$variation],
        'field_brand' => 'Acme',
        'status' => TRUE,
      ])->save();
    }
    // Start the run with empty entity caches, so freeing the fixtures cannot
    // mask growth during the run.
    $entity_type_manager = $this->container->get('entity_type.manager');
    $entity_type_manager->getStorage('commerce_product_variation')->resetCache();
    $entity_type_manager->getStorage('commerce_product')->resetCache();
    $this->container->get('entity.memory_cache')->deleteAll();
    gc_collect_cycles();
  }

  /**
   * Creates a feed whose image is a fixed URL, so items need no files.
   */
  protected function scaleFeed(int $batch_size): void {
    // The probe on, as in the recorded measurements: the heavier case.
    $feed = $this->createFeed(['batch_size' => $batch_size, 'price' => ['probe' => TRUE]]);
    $feed->set('mapping', [
      'image_link' => ['source' => 'static', 'value' => 'https://shop.example.test/part.png'],
    ] + $feed->getMapping())->save();
  }

  /**
   * Memory stays flat from chunk to chunk.
   */
  public function testMemoryIsFlat(): void {
    $this->createMany(240);
    $this->scaleFeed(20);
    $memory = [];
    $summary = $this->container->get('commerce_merchant_feed.runner')->runNow(
      MerchantFeed::load('acme_us'),
      FeedRunner::PIPELINE_GENERATE,
      FALSE,
      static function (RunState $state) use (&$memory): void {
        gc_collect_cycles();
        $memory[] = memory_get_usage();
      },
    );
    $this->assertSame(240, $summary['included']);
    // Chunk 3 against chunk 11: caches are warm by then; growth would mean
    // something accumulates per variation. 64 KiB over 160 variations is
    // 400 bytes each, well under one item's output.
    $growth = $memory[11] - $memory[3];
    $this->assertLessThan(64 * 1024, $growth, sprintf('Memory grew %d bytes over 160 variations.', $growth));
  }

  /**
   * Measures generation and validation throughput for a large catalog.
   */
  public function testThroughput(): void {
    $count = (int) getenv('CMF_SCALE_VARIATIONS');
    if ($count <= 0) {
      $this->markTestSkipped('Set CMF_SCALE_VARIATIONS to measure throughput.');
    }
    $started = microtime(TRUE);
    $this->createMany($count);
    $created = microtime(TRUE) - $started;
    $this->scaleFeed(100);
    $feed = MerchantFeed::load('acme_us');
    $runner = $this->container->get('commerce_merchant_feed.runner');

    $peak_before = memory_get_peak_usage();
    $chunk_times = [];
    $usage = [];
    $last = microtime(TRUE);
    $started = microtime(TRUE);
    $summary = $runner->runNow($feed, FeedRunner::PIPELINE_GENERATE, FALSE, static function () use (&$chunk_times, &$last, &$usage): void {
      $now = microtime(TRUE);
      $chunk_times[] = $now - $last;
      $last = $now;
      gc_collect_cycles();
      $usage[] = memory_get_usage();
    });
    $generate = microtime(TRUE) - $started;
    $this->assertSame($count, $summary['included']);
    sort($chunk_times);
    $p95 = $chunk_times[(int) floor(count($chunk_times) * 0.95) - 1] ?? 0.0;

    $feed->set('price', ['use_list_price' => TRUE, 'probe' => FALSE])->save();
    $started = microtime(TRUE);
    $runner->runNow($feed, FeedRunner::PIPELINE_VALIDATE);
    $without_probe = microtime(TRUE) - $started;

    $sizes = [];
    foreach (['google.xml', 'google.tsv', 'openai.jsonl'] as $file) {
      $sizes[$file] = filesize('public://commerce_merchant_feed/acme_us/' . $file);
    }
    $report = sprintf(
      "variations=%d created_in=%.1fs generate=%.1fs (%.2f ms/variation, 3 formats, probe on) chunk_p95=%.3fs validate_without_probe=%.1fs memory_growth_first_to_last_chunk=%.2fMB peak_memory=%.1fMB (before run %.1fMB) xml=%.1fMB tsv=%.1fMB jsonl=%.1fMB\n",
      $count,
      $created,
      $generate,
      $generate / $count * 1000,
      $p95,
      $without_probe,
      (end($usage) - reset($usage)) / 1048576,
      memory_get_peak_usage() / 1048576,
      $peak_before / 1048576,
      $sizes['google.xml'] / 1048576,
      $sizes['google.tsv'] / 1048576,
      $sizes['openai.jsonl'] / 1048576,
    );
    // Memory after every tenth of the run, relative to the first chunk.
    $curve = [];
    $last_index = count($usage) - 1;
    for ($tenth = 0; $tenth <= 10; $tenth++) {
      $index = (int) round($last_index * $tenth / 10);
      $curve[] = round(($usage[$index] - $usage[0]) / 1048576, 2);
    }
    $report .= 'memory_curve_mb=' . implode(',', $curve) . "\n";
    file_put_contents(sys_get_temp_dir() . '/commerce_merchant_feed_scale.txt', $report, FILE_APPEND);
    $this->assertLessThan(5 * 1024 * 1024, end($usage) - reset($usage), 'Memory does not grow with the catalog.');
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Batch API callbacks that drive a run from the admin UI.
 *
 * Each batch request processes chunks for about a second, then reports
 * progress, so the browser shows a moving progress bar and no request runs
 * long.
 */
final class RunBatch {

  /**
   * Processes chunks of a run.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string $pipeline
   *   The pipeline.
   * @param string $run_id
   *   The run ID.
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public static function process(string $feed_id, string $pipeline, string $run_id, array|\ArrayAccess &$context): void {
    $runner = \Drupal::service('commerce_merchant_feed.runner');
    $context['results']['feed'] = $feed_id;
    $context['results']['pipeline'] = $pipeline;
    $deadline = microtime(TRUE) + 1.0;
    do {
      try {
        $finished = $runner->processChunk($feed_id, $pipeline, $run_id);
      }
      catch (RetryLaterException $e) {
        // Google asked to slow down: hand the run to cron instead of holding
        // the browser for minutes.
        \Drupal::queue(FeedRunner::QUEUE)->createItem([
          'feed' => $feed_id,
          'pipeline' => $pipeline,
          'run_id' => $run_id,
        ]);
        $context['results']['queued'] = TRUE;
        $context['finished'] = 1;
        return;
      }
    } while (!$finished && microtime(TRUE) < $deadline);

    $state = $runner->getState($feed_id, $pipeline);
    if ($finished || $state === NULL) {
      $context['finished'] = 1;
      return;
    }
    $context['message'] = new TranslatableMarkup('Processed @processed of about @total variations.', [
      '@processed' => $state->processed,
      '@total' => $state->total,
    ]);
    // Never report 1 before the run is over: the sweep phase follows items.
    $context['finished'] = $state->total > 0 ? min(0.99, $state->processed / $state->total) : 0.5;
  }

  /**
   * Reports the outcome of a run.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, mixed> $results
   *   The batch results.
   * @param array<int, mixed> $operations
   *   Unprocessed operations.
   * @param string $elapsed
   *   The elapsed time.
   */
  public static function finished(bool $success, array $results, array $operations, string $elapsed): void {
    $messenger = \Drupal::messenger();
    $feed_id = (string) ($results['feed'] ?? '');
    $pipeline = (string) ($results['pipeline'] ?? '');
    if (!$success) {
      $messenger->addError(new TranslatableMarkup('The run stopped unexpectedly. Check the log, then start it again.'));
      return;
    }
    if (!empty($results['queued'])) {
      $messenger->addWarning(new TranslatableMarkup('The Merchant API asked to slow down. The run continues in the background on the next cron runs.'));
      return;
    }
    $runner = \Drupal::service('commerce_merchant_feed.runner');
    $summary = $runner->getSummary($feed_id, $pipeline) ?? [];
    if (empty($summary['success'])) {
      $messenger->addError(new TranslatableMarkup('The run failed: @error', ['@error' => (string) ($summary['error'] ?? '')]));
      return;
    }
    $messenger->addStatus(match ($pipeline) {
      FeedRunner::PIPELINE_PUSH => new TranslatableMarkup('Push finished: @pushed sent, @unchanged unchanged, @deleted deleted, @failed refused by Google.', [
        '@pushed' => $summary['pushed'],
        '@unchanged' => $summary['unchanged'],
        '@deleted' => $summary['deleted'],
        '@failed' => $summary['failed'],
      ]),
      FeedRunner::PIPELINE_PURGE => new TranslatableMarkup('Deleted from Merchant Center: @deleted.', ['@deleted' => $summary['deleted']]),
      FeedRunner::PIPELINE_STATUS => new TranslatableMarkup('Merchant Center status read. Matched: @matched. Disapproved: @disapproved. Limited: @limited. No longer listed: @missing.', [
        '@matched' => $summary['included'],
        '@disapproved' => $summary['failed'],
        '@limited' => $summary['warnings'],
        '@missing' => $summary['excluded'],
      ]),
      default => new TranslatableMarkup('Included: @included. Left out: @excluded. Warnings: @warnings.', [
        '@included' => $summary['included'],
        '@excluded' => $summary['excluded'],
        '@warnings' => $summary['warnings'],
      ]),
    });
  }

}

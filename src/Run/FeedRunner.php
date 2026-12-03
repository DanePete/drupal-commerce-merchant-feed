<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Feed\BuildContext;
use Drupal\commerce_merchant_feed\Feed\BuildResult;
use Drupal\commerce_merchant_feed\Feed\Issue;
use Drupal\commerce_merchant_feed\Feed\IssueSeverity;
use Drupal\commerce_merchant_feed\Feed\ItemBuilder;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatInterface;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager;
use Drupal\commerce_merchant_feed\MerchantApi\ApiException;
use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\MerchantApi\ProductInputMapper;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;

/**
 * Runs feed pipelines in chunks of a bounded number of variations.
 *
 * A run walks variation IDs in ascending order, a batch at a time, keeping
 * only its cursor and counters between chunks. Memory stays flat however big
 * the catalog, and the same chunk processor serves the queue (cron), the
 * Batch API (admin UI) and Drush.
 *
 * Pipelines:
 * - generate: writes every enabled file format to a hidden temporary file in
 *   the feed's directory and renames it over the published file only when the
 *   run completes, so a half-written feed is never served.
 * - validate: builds every item and records issues; writes nothing.
 * - push: sends new or changed items to the Merchant API, skipping those whose
 *   payload hash is unchanged unless they are due a refresh before Google
 *   expires them, then deletes products it pushed earlier that are no longer
 *   eligible (unpublished, deleted, out of the feed's scope), unless that
 *   would delete more than the feed's deletion limit.
 * - purge: deletes everything the feed ever pushed.
 * - status: reads Merchant Center's verdict on every pushed product (approved,
 *   limited, disapproved, pending, with Google's issues) for the report.
 *
 * Starting a run supersedes any earlier run of the same pipeline; chunks of
 * the old run find they are stale and stop.
 */
class FeedRunner {

  public const PIPELINE_GENERATE = 'generate';
  public const PIPELINE_VALIDATE = 'validate';
  public const PIPELINE_PUSH = 'push';
  public const PIPELINE_PURGE = 'purge';
  public const PIPELINE_STATUS = 'status';

  /**
   * Every pipeline.
   */
  public const PIPELINES = [
    self::PIPELINE_GENERATE,
    self::PIPELINE_VALIDATE,
    self::PIPELINE_PUSH,
    self::PIPELINE_PURGE,
    self::PIPELINE_STATUS,
  ];

  /**
   * Products per page when reading statuses back from Merchant Center.
   */
  public const STATUS_PAGE_SIZE = 1000;

  /**
   * Seconds a chunk holds the feed pipeline lock; renewed while it works.
   */
  public const LOCK_TIMEOUT = 900.0;

  /**
   * Renew the chunk lock when it was last taken this many seconds ago.
   */
  public const LOCK_RENEW_AFTER = 60;

  /**
   * The queue chunks run through.
   */
  public const QUEUE = 'commerce_merchant_feed';

  /**
   * A run with no progress for this long is presumed dead and replaceable.
   */
  public const STALE_AFTER = 21600;

  /**
   * Build contexts by run ID, so a long Drush run prepares once.
   *
   * @var array<string, \Drupal\commerce_merchant_feed\Feed\BuildContext>
   */
  protected array $contexts = [];

  /**
   * Exception classes already logged, per run.
   *
   * A failing resolver is logged once per run, not once per variation.
   *
   * @var array<string, array<string, true>>
   */
  protected array $loggedFailures = [];

  /**
   * When each held lock was last taken, by lock name.
   *
   * @var array<string, int>
   */
  protected array $lockTaken = [];

  /**
   * Constructs the runner.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValueFactory
   *   The key-value factory.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend.
   * @param \Drupal\commerce_merchant_feed\Feed\ItemBuilder $itemBuilder
   *   The item builder.
   * @param \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager $formatManager
   *   The format plugin manager.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   * @param \Drupal\commerce_merchant_feed\Run\IssueStore $issueStore
   *   The issue store.
   * @param \Drupal\commerce_merchant_feed\Run\SyncStore $syncStore
   *   The sync store.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient $apiClient
   *   The Merchant API client.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader $credentialsLoader
   *   The credentials loader.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\ProductInputMapper $mapper
   *   The ProductInput mapper.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface $streamWrapperManager
   *   The stream wrapper manager.
   * @param \Drupal\commerce_merchant_feed\Run\OfferClaims $offerClaims
   *   The item ID claims of runs.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected LockBackendInterface $lock,
    protected ItemBuilder $itemBuilder,
    protected FeedFormatManager $formatManager,
    protected FileSystemInterface $fileSystem,
    protected IssueStore $issueStore,
    protected SyncStore $syncStore,
    protected MerchantApiClient $apiClient,
    protected CredentialsLoader $credentialsLoader,
    protected ProductInputMapper $mapper,
    protected QueueFactory $queueFactory,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected OfferClaims $offerClaims,
  ) {}

  /**
   * Returns the cache tag of a feed's run status, for admin pages.
   */
  public static function statusCacheTag(string $feed_id): string {
    return 'commerce_merchant_feed_status:' . $feed_id;
  }

  /**
   * Starts a run, superseding any run of the same pipeline.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param string $pipeline
   *   A PIPELINE_* constant.
   * @param bool $force
   *   For pushes: resend items whose payload has not changed.
   * @param bool $allow_mass_delete
   *   For pushes and generations: delete, or publish files that leave out,
   *   more than the feed's deletion limit. Only for an admin who has seen why
   *   so many products left the feed.
   *
   * @return \Drupal\commerce_merchant_feed\Run\RunState
   *   The new run.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the feed cannot run as configured.
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   *   When another process is busy with the feed.
   */
  public function start(MerchantFeedInterface $feed, string $pipeline, bool $force = FALSE, bool $allow_mass_delete = FALSE): RunState {
    $this->assertPipeline($pipeline);
    if ($pipeline === self::PIPELINE_GENERATE && !$feed->getFormats()) {
      throw new FeedConfigurationException(sprintf('Merchant feed "%s" has no file formats enabled.', $feed->id()));
    }
    $api_only = in_array($pipeline, [self::PIPELINE_PURGE, self::PIPELINE_STATUS], TRUE);
    if ($api_only || $pipeline === self::PIPELINE_PUSH) {
      $this->assertApiConfigured($feed);
    }
    $context = $api_only ? NULL : $this->itemBuilder->prepare($feed);

    $this->acquire((string) $feed->id(), $pipeline);
    try {
      $old = $this->getState((string) $feed->id(), $pipeline);
      if ($old) {
        $this->deleteTemporaryFiles($old);
        $this->offerClaims->delete($old->feedId, $old->runId);
      }
      $state = new RunState(
        runId: Crypt::randomBytesBase64(18),
        feedId: (string) $feed->id(),
        pipeline: $pipeline,
        started: $this->time->getCurrentTime(),
        force: $force,
        phase: $pipeline === self::PIPELINE_PURGE ? RunState::PHASE_SWEEP : RunState::PHASE_ITEMS,
        allowMassDelete: $allow_mass_delete,
      );
      if ($context !== NULL) {
        $state->total = (int) $this->variationQuery($feed, $context->store, 0)->count()->execute();
        $this->contexts[$state->runId] = $context;
      }
      if ($pipeline === self::PIPELINE_GENERATE && $context !== NULL) {
        $state->files = $this->openFiles($feed, $state, $context);
      }
      $this->saveState($state);
    }
    finally {
      $this->release((string) $feed->id(), $pipeline);
    }
    return $state;
  }

  /**
   * Starts a run and hands it to the queue, for cron to work through.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the feed cannot run as configured.
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   *   When another process is busy with the feed.
   */
  public function enqueue(MerchantFeedInterface $feed, string $pipeline, bool $force = FALSE, bool $allow_mass_delete = FALSE): RunState {
    $state = $this->start($feed, $pipeline, $force, $allow_mass_delete);
    $this->queueFactory->get(self::QUEUE)->createItem([
      'feed' => $state->feedId,
      'pipeline' => $state->pipeline,
      'run_id' => $state->runId,
    ]);
    return $state;
  }

  /**
   * Processes the next chunk of a run.
   *
   * @return bool
   *   TRUE when the run is over (finished, aborted or superseded).
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   *   When the chunk must be retried later; nothing was lost.
   */
  public function processChunk(string $feed_id, string $pipeline, string $run_id): bool {
    $this->assertPipeline($pipeline);
    $this->acquire($feed_id, $pipeline);
    try {
      $state = $this->getState($feed_id, $pipeline);
      if ($state === NULL || $state->runId !== $run_id) {
        return TRUE;
      }
      $feed = $this->entityTypeManager->getStorage('commerce_merchant_feed')->load($feed_id);
      if (!$feed instanceof MerchantFeedInterface || (!$feed->status() && $pipeline !== self::PIPELINE_PURGE)) {
        $this->abort($state, 'The feed was disabled or deleted while the run was in progress.');
        return TRUE;
      }
      try {
        if ($pipeline === self::PIPELINE_STATUS) {
          return $this->statusChunk($feed, $state);
        }
        return $state->phase === RunState::PHASE_SWEEP
          ? $this->sweepChunk($feed, $state)
          : $this->itemsChunk($feed, $state);
      }
      catch (RetryLaterException $e) {
        throw $e;
      }
      catch (FeedConfigurationException | ApiException $e) {
        if ($e instanceof ApiException && $e->retryable) {
          throw new RetryLaterException(max(60, $e->retryAfter), $e->getMessage());
        }
        $this->abort($state, $e->getMessage());
        return TRUE;
      }
      catch (\Throwable $e) {
        // Items are isolated one by one; anything reaching here broke the
        // chunk itself. Stop the run rather than let the queue retry it
        // forever, or an \Error abort cron for every other module.
        $this->abort($state, sprintf('Unexpected %s in %s line %d.', get_class($e), basename($e->getFile()), $e->getLine()));
        return TRUE;
      }
    }
    finally {
      $this->release($feed_id, $pipeline);
    }
  }

  /**
   * Runs a whole run in this process; for Drush and tests.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param string $pipeline
   *   A PIPELINE_* constant.
   * @param bool $force
   *   For pushes: resend unchanged items.
   * @param callable|null $progress
   *   Called after each chunk with the RunState.
   * @param callable|null $wait
   *   Called with a RetryLaterException; return FALSE to stop waiting and
   *   leave the run to the queue. Defaults to giving up at once.
   * @param bool $allow_mass_delete
   *   For pushes: delete beyond the feed's deletion limit.
   *
   * @return array<string, mixed>
   *   The run summary.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the feed cannot run as configured.
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   *   When another process is busy with the feed.
   */
  public function runNow(MerchantFeedInterface $feed, string $pipeline, bool $force = FALSE, ?callable $progress = NULL, ?callable $wait = NULL, bool $allow_mass_delete = FALSE): array {
    $state = $this->start($feed, $pipeline, $force, $allow_mass_delete);
    do {
      try {
        $finished = $this->processChunk($state->feedId, $pipeline, $state->runId);
      }
      catch (RetryLaterException $e) {
        if ($wait === NULL || $wait($e) === FALSE) {
          $this->queueFactory->get(self::QUEUE)->createItem([
            'feed' => $state->feedId,
            'pipeline' => $pipeline,
            'run_id' => $state->runId,
          ]);
          return ['queued' => TRUE, 'error' => $e->getMessage()] + ($this->getSummary($state->feedId, $pipeline) ?? []);
        }
        $finished = FALSE;
      }
      $current = $this->getState($state->feedId, $pipeline);
      if ($progress && $current) {
        $progress($current);
      }
    } while (!$finished);
    return $this->getSummary($state->feedId, $pipeline) ?? [];
  }

  /**
   * Returns the run in progress, if any.
   */
  public function getState(string $feed_id, string $pipeline): ?RunState {
    $values = $this->runs()->get($feed_id . ':' . $pipeline);
    return is_array($values) ? RunState::fromArray($values) : NULL;
  }

  /**
   * Whether a live (not stale) run of the pipeline is in progress.
   */
  public function isRunning(string $feed_id, string $pipeline): bool {
    $state = $this->getState($feed_id, $pipeline);
    return $state !== NULL && $this->time->getCurrentTime() - $state->updated < self::STALE_AFTER;
  }

  /**
   * Returns the summary of the last finished run of a pipeline.
   *
   * @return array<string, mixed>|null
   *   The summary: run_id, started, finished, success, error, counters and
   *   last_success.
   */
  public function getSummary(string $feed_id, string $pipeline): ?array {
    $summary = $this->summaries()->get($feed_id . ':' . $pipeline);
    return is_array($summary) ? $summary : NULL;
  }

  /**
   * Returns how many products change syncs deleted since the last full push.
   *
   * Change syncs work in batches; the deletion limit holds across all of
   * them until a full push, which checks every pushed product, succeeds.
   */
  public function getChangeDeletions(string $feed_id): int {
    return (int) $this->summaries()->get($feed_id . ':change_deleted', 0);
  }

  /**
   * Adds to the products change syncs deleted since the last full push.
   */
  public function addChangeDeletions(string $feed_id, int $count): void {
    if ($count > 0) {
      $this->summaries()->set($feed_id . ':change_deleted', $this->getChangeDeletions($feed_id) + $count);
    }
  }

  /**
   * Returns the run whose issues the report shows.
   */
  public function getReportRunId(string $feed_id): ?string {
    $run_id = $this->summaries()->get($feed_id . ':report');
    return is_string($run_id) ? $run_id : NULL;
  }

  /**
   * Records that a run could not even start, e.g. its store was deleted.
   *
   * Cron then waits a full interval before trying again instead of logging
   * the same error on every cron run.
   */
  public function recordFailure(string $feed_id, string $pipeline, string $reason): void {
    $now = $this->time->getCurrentTime();
    $state = new RunState('', $feed_id, $pipeline, $now);
    $this->summaries()->set($feed_id . ':' . $pipeline, $this->summarize($state, FALSE, $reason, $now));
    $this->cacheTagsInvalidator->invalidateTags([self::statusCacheTag($feed_id)]);
    $this->logger->error('Merchant feed %feed: @pipeline could not start: @reason', [
      '%feed' => $feed_id,
      '@pipeline' => $pipeline,
      '@reason' => $reason,
    ]);
  }

  /**
   * Cancels a run in progress, removing its temporary files.
   */
  public function cancel(string $feed_id, string $pipeline): void {
    $this->acquire($feed_id, $pipeline);
    try {
      $state = $this->getState($feed_id, $pipeline);
      if ($state) {
        $this->abort($state, 'Cancelled.');
      }
    }
    finally {
      $this->release($feed_id, $pipeline);
    }
  }

  /**
   * Removes everything stored for a deleted feed.
   */
  public function deleteFeedData(string $feed_id, string $directory): void {
    foreach (self::PIPELINES as $pipeline) {
      $this->runs()->delete($feed_id . ':' . $pipeline);
      $this->summaries()->delete($feed_id . ':' . $pipeline);
    }
    $this->summaries()->delete($feed_id . ':report');
    $this->summaries()->delete($feed_id . ':change_deleted');
    $this->issueStore->delete($feed_id);
    $this->syncStore->delete($feed_id);
    $this->offerClaims->delete($feed_id);
    if (is_dir($directory)) {
      $this->fileSystem->deleteRecursive($directory);
    }
  }

  /**
   * Returns the published file URI of a format.
   */
  public function getFileUri(MerchantFeedInterface $feed, string $format_id): ?string {
    if (!$this->formatManager->hasDefinition($format_id)) {
      return NULL;
    }
    return $feed->getFileDirectory() . '/' . $this->formatManager->getDefinition($format_id)['filename'];
  }

  /**
   * Processes one chunk of the items phase.
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   */
  protected function itemsChunk(MerchantFeedInterface $feed, RunState $state): bool {
    $context = $this->contexts[$state->runId] ??= $this->itemBuilder->prepare($feed);
    $ids = array_values(array_map('intval', $this->variationQuery($feed, $context->store, $state->lastId)->range(0, $feed->getBatchSize())->execute()));
    if (!$ids) {
      return $this->finishItems($feed, $state);
    }

    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $results = [];
    $product_ids = [];
    $gaps = [];
    $formats = $state->pipeline === self::PIPELINE_PUSH ? [] : $this->formats($feed);
    foreach ($storage->loadMultiple($ids) as $variation) {
      if ($variation instanceof ProductVariationInterface) {
        $result = $this->buildIsolated($variation, $context, $state);
        $results[] = $result;
        $product_ids[$result->productId] = $result->productId;
      }
      $this->renewLock($state->feedId, $state->pipeline);
    }
    // One variation per item ID: the lowest, in files and pushes alike.
    $results = $this->offerClaims->exclude($state->feedId, $state->runId, $results);
    foreach ($results as $index => $result) {
      [$results[$index], $gaps[$result->variationId]] = $this->checkFormats($result, $formats);
    }

    if ($state->pipeline === self::PIPELINE_PUSH) {
      // Push first: if Google asks to retry later, nothing below has run and
      // the chunk repeats cleanly.
      $this->pushResults($feed, $state, $results);
    }
    if ($state->pipeline === self::PIPELINE_GENERATE) {
      $this->appendItems($state, $results, $context, $gaps);
    }

    $this->issueStore->record($state->feedId, $state->runId, $results);
    foreach ($results as $result) {
      $result->isIncluded() ? $state->included++ : $state->excluded++;
      $state->warnings += $result->count(IssueSeverity::Warning);
    }
    $state->processed += count($ids);
    $state->lastId = max($ids);
    $this->saveState($state);

    // Keep memory flat across a long run.
    $storage->resetCache($ids);
    $this->entityTypeManager->getStorage('commerce_product')->resetCache(array_values(array_filter($product_ids)));
    $this->entityTypeManager->getAccessControlHandler('commerce_product')->resetCache();
    $this->entityTypeManager->getAccessControlHandler('commerce_product_variation')->resetCache();
    return FALSE;
  }

  /**
   * Builds one variation, turning any failure into an issue.
   *
   * One variation whose price resolver, availability source, subscriber or
   * URL throws must not stop the run: it is left out with "build_failed",
   * and its Merchant Center product is kept (see PushPolicy::KEEP_CODES).
   * The exception's message is not stored or logged, as it may hold data;
   * its class and location are, once per run.
   */
  protected function buildIsolated(ProductVariationInterface $variation, BuildContext $context, RunState $state): BuildResult {
    try {
      return $this->itemBuilder->build($variation, $context);
    }
    catch (\Throwable $e) {
      $class = get_class($e);
      if (!isset($this->loggedFailures[$state->runId][$class])) {
        $this->loggedFailures[$state->runId][$class] = TRUE;
        $this->logger->error('Merchant feed %feed: building variation @id failed with @class in @file line @line. Variations failing the same way this run are left out and not logged again.', [
          '%feed' => $state->feedId,
          '@id' => $variation->id(),
          '@class' => $class,
          '@file' => basename($e->getFile()),
          '@line' => $e->getLine(),
        ]);
      }
      return new BuildResult((int) $variation->id(), (int) $variation->getProductId(), (string) $variation->getSku(), NULL, [
        Issue::error('build_failed', '', new TranslatableMarkup('Building the item failed with @class, so it was left out this time; see the site log.', ['@class' => $class])),
      ]);
    }
  }

  /**
   * Returns the feed's format plugins.
   *
   * @return array<string, \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatInterface>
   *   Formats keyed by plugin ID.
   */
  protected function formats(MerchantFeedInterface $feed): array {
    $formats = [];
    foreach ($feed->getFormats() as $format_id) {
      if ($this->formatManager->hasDefinition($format_id)) {
        $format = $this->formatManager->createInstance($format_id);
        assert($format instanceof FeedFormatInterface);
        $formats[$format_id] = $format;
      }
    }
    return $formats;
  }

  /**
   * Finds formats an included item lacks a required attribute for.
   *
   * @param \Drupal\commerce_merchant_feed\Feed\BuildResult $result
   *   The result.
   * @param array<string, \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatInterface> $formats
   *   The feed's formats.
   *
   * @return array{0: \Drupal\commerce_merchant_feed\Feed\BuildResult, 1: array<string, true>}
   *   The result with a warning per gap, and the format IDs to skip it in.
   */
  protected function checkFormats(BuildResult $result, array $formats): array {
    if ($result->item === NULL) {
      return [$result, []];
    }
    $issues = [];
    $skip = [];
    foreach ($formats as $format_id => $format) {
      foreach ($format->requiredAttributes() as $attribute) {
        if (!$result->item->has($attribute)) {
          $skip[$format_id] = TRUE;
          $issues[] = Issue::warning('format_missing_' . $attribute, $attribute, new TranslatableMarkup('Left out of @format, which requires @attribute.', [
            '@format' => $format->label(),
            '@attribute' => $attribute,
          ]));
        }
      }
    }
    return [$issues ? $result->withIssues($issues) : $result, $skip];
  }

  /**
   * Ends the items phase.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   */
  protected function finishItems(MerchantFeedInterface $feed, RunState $state): bool {
    if ($state->pipeline === self::PIPELINE_PUSH) {
      $refusal = $this->checkDeletions($feed, $state);
      if ($refusal !== NULL) {
        $this->complete($state, $refusal);
        return TRUE;
      }
      $state->phase = RunState::PHASE_SWEEP;
      $this->saveState($state);
      return FALSE;
    }
    if ($state->pipeline === self::PIPELINE_GENERATE) {
      $refusal = $this->checkPublication($feed, $state);
      if ($refusal !== NULL) {
        // The last complete files stay published.
        $this->deleteTemporaryFiles($state);
        $state->files = [];
        $this->complete($state, $refusal);
        return TRUE;
      }
      $context = $this->contexts[$state->runId] ?? $this->itemBuilder->prepare($feed);
      foreach ($state->files as $format_id => $temporary) {
        $format = $this->formatManager->createInstance($format_id);
        assert($format instanceof FeedFormatInterface);
        $this->write($temporary, $format->footer($context->feedContext));
        try {
          // A rename within one directory on local file systems: readers see
          // the old file or the new one, never a partial file.
          $this->fileSystem->move($temporary, $feed->getFileDirectory() . '/' . $format->getFilename(), FileExists::Replace);
        }
        catch (FileException $e) {
          throw new FeedConfigurationException(sprintf('Publishing %s failed: %s', $format->getFilename(), $e->getMessage()), 0, $e);
        }
      }
      $state->files = [];
    }
    $this->complete($state);
    return TRUE;
  }

  /**
   * Refuses a sweep that would delete more than the feed's deletion limit.
   *
   * A permission slip (anonymous users losing "View products"), a pricing
   * module, a stock mapping mistake or an outage can leave most of a catalog
   * out of one run. Deleting it all from Merchant Center would restart
   * Google's review for every product, so such a run stops and says why.
   *
   * @return string|null
   *   The reason the sweep was refused, or NULL to go ahead.
   */
  protected function checkDeletions(MerchantFeedInterface $feed, RunState $state): ?string {
    if ($state->allowMassDelete) {
      return NULL;
    }
    $candidates = $this->syncStore->count($state->feedId, $state->runId);
    $pushed = $this->syncStore->count($state->feedId);
    $limit = $feed->getDeletionLimit($pushed);
    if ($candidates <= $limit) {
      return NULL;
    }
    return sprintf(
      'Refused to delete %d of %d products from Merchant Center: the limit is %d per run. Most frequent reasons this run: %s. Fix the cause, or push again allowing mass deletion.',
      $candidates,
      $pushed,
      $limit,
      $this->errorReasons($state),
    );
  }

  /**
   * Refuses to publish files that leave out more than the deletion limit.
   *
   * Merchant Center deletes every product missing from the latest fetch of
   * a file, so a file built during a price service outage or after a
   * permission slip would empty it as surely as a push sweep. The new files
   * are compared with the item count of the files published last.
   *
   * @return string|null
   *   The reason publishing was refused, or NULL to go ahead.
   */
  protected function checkPublication(MerchantFeedInterface $feed, RunState $state): ?string {
    if ($state->allowMassDelete) {
      return NULL;
    }
    $published = (int) ($this->getSummary($state->feedId, $state->pipeline)['published'] ?? 0);
    $dropped = $published - $state->included;
    $limit = $feed->getDeletionLimit($published);
    if ($published === 0 || $dropped <= $limit) {
      return NULL;
    }
    return sprintf(
      'Refused to publish feed files that leave out %d of the %d products published last time: the limit is %d per run. Most frequent reasons this run: %s. Fix the cause, or generate again allowing mass deletion.',
      $dropped,
      $published,
      $limit,
      $this->errorReasons($state),
    );
  }

  /**
   * Lists the most frequent reasons items were left out of a run.
   */
  protected function errorReasons(RunState $state): string {
    $reasons = [];
    foreach ($this->issueStore->summary($state->feedId, $state->runId, 10) as $group) {
      if ($group['severity'] === IssueSeverity::Error->value && count($reasons) < 3) {
        $reasons[] = sprintf('%s (%d)', $group['code'], $group['count']);
      }
    }
    return $reasons ? implode(', ', $reasons) : 'none recorded';
  }

  /**
   * Processes one chunk of the sweep phase: deletes ineligible products.
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   */
  protected function sweepChunk(MerchantFeedInterface $feed, RunState $state): bool {
    $rows = $this->syncStore->unseen($state->feedId, $state->runId, min($feed->getBatchSize(), MerchantApiClient::MAX_BATCH));
    if (!$rows) {
      if (!$state->orphansDone) {
        $this->sweepOrphans($feed, $state);
        $state->orphansDone = TRUE;
        $this->saveState($state);
        return FALSE;
      }
      $this->complete($state);
      return TRUE;
    }
    $credentials = $this->credentialsLoader->load($feed->getCredentialsKeyId());
    $targets = [];
    foreach ($rows as $variation_id => $row) {
      $targets[$variation_id] = ['name' => (string) $row->name, 'data_source' => (string) $row->data_source];
    }
    // A purge deletes everything; a push keeps offers that a variation it
    // saw this run shares.
    $shared = $state->pipeline === self::PIPELINE_PURGE ? [] : $this->syncStore->keepShared($state->feedId, $targets, array_keys($targets), $state->runId);
    $results = $this->apiClient->deleteProductInputs($credentials, array_diff_key($targets, $shared));
    $deleted = [];
    $retry_after = 0;
    $retry = FALSE;
    foreach ($rows as $variation_id => $row) {
      $result = $results[$variation_id] ?? NULL;
      if (isset($shared[$variation_id])) {
        // Only the row goes; the product stays for the variation sharing it.
        $this->syncStore->delete($state->feedId, [(int) $variation_id]);
      }
      elseif ($result && $result->isSuccess()) {
        $deleted[] = (int) $variation_id;
      }
      elseif ($result === NULL || $result->isRetryable()) {
        $retry = TRUE;
        $retry_after = max($retry_after, $result !== NULL ? $result->retryAfter : 0);
      }
      else {
        // Retried by the next run's sweep, whose ID differs from seen_run.
        $this->syncStore->save($state->feedId, (int) $variation_id, (string) $row->name, (string) $row->data_source, '', SyncStore::DELETE_FAILED, $result->error, $state->runId, $this->time->getCurrentTime());
        $state->failed++;
        $this->logger->warning('Merchant feed %feed could not delete @name from Merchant Center: @error', [
          '%feed' => $state->feedId,
          '@name' => $row->name,
          '@error' => $result->error,
        ]);
      }
    }
    $this->syncStore->delete($state->feedId, $deleted);
    $state->deleted += count($deleted);
    $this->saveState($state);
    if ($retry) {
      throw new RetryLaterException(max(60, $retry_after), 'The Merchant API asked to retry deletions later.');
    }
    return FALSE;
  }

  /**
   * Retries deleting products left under old names (one batch per run).
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   */
  protected function sweepOrphans(MerchantFeedInterface $feed, RunState $state): void {
    $orphans = $this->syncStore->orphans($state->feedId, MerchantApiClient::MAX_BATCH);
    if (!$orphans) {
      return;
    }
    $targets = [];
    foreach ($orphans as $name => $orphan) {
      $targets[$name] = ['name' => (string) $name, 'data_source' => (string) $orphan->data_source];
    }
    // A name a variation holds again (renamed back, or shared) is no longer
    // an orphan.
    $deleted = array_map('strval', array_keys($this->syncStore->keepShared($state->feedId, $targets, [])));
    $now = $this->time->getCurrentTime();
    foreach ($this->apiClient->deleteProductInputs($this->credentialsLoader->load($feed->getCredentialsKeyId()), array_diff_key($targets, array_flip($deleted))) as $name => $result) {
      if ($result->isSuccess()) {
        $deleted[] = (string) $name;
        $state->deleted++;
      }
      else {
        $this->syncStore->addOrphan($state->feedId, (string) $name, $targets[$name]['data_source'], $result->error, $now);
      }
    }
    $this->syncStore->deleteOrphans($state->feedId, $deleted);
  }

  /**
   * Reads one page of product statuses back from Merchant Center.
   *
   * Only products of this feed's data source, language and label count. A
   * product's status: disapproved if any issue disapproves it, limited if any
   * demotes it, pending while no country has approved it yet, else approved.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   */
  protected function statusChunk(MerchantFeedInterface $feed, RunState $state): bool {
    $credentials = $this->credentialsLoader->load($feed->getCredentialsKeyId());
    $account = $feed->getMerchantAccountId();
    $page = $this->apiClient->listProducts($credentials, $account, $state->cursor !== '' ? $state->cursor : NULL, self::STATUS_PAGE_SIZE);
    $statuses = [];
    foreach ((array) ($page['products'] ?? []) as $product) {
      if (!is_array($product) || ($product['dataSource'] ?? '') !== $feed->getDataSourceName()
        || ($product['contentLanguage'] ?? '') !== $feed->getGoogleContentLanguage()
        || ($product['feedLabel'] ?? '') !== $feed->getFeedLabel()) {
        continue;
      }
      $name = MerchantApiClient::productInputName($account, (string) $product['contentLanguage'], (string) $product['feedLabel'], (string) ($product['offerId'] ?? ''));
      $product_status = (array) ($product['productStatus'] ?? []);
      $expires = strtotime((string) ($product_status['googleExpirationDate'] ?? ''));
      $statuses[$name] = self::googleStatus($product_status) + ['expires' => $expires !== FALSE ? $expires : 0];
    }
    $state->processed += count((array) ($page['products'] ?? []));
    $state->included += $this->syncStore->saveGoogleStatuses($state->feedId, $statuses, $this->time->getCurrentTime());
    foreach ($statuses as $status) {
      if ($status['status'] === SyncStore::GOOGLE_DISAPPROVED) {
        $state->failed++;
      }
      elseif ($status['status'] === SyncStore::GOOGLE_LIMITED) {
        $state->warnings++;
      }
    }
    $next = (string) ($page['nextPageToken'] ?? '');
    if ($next !== '') {
      $state->cursor = $next;
      $this->saveState($state);
      return FALSE;
    }
    // Pushed products Merchant Center no longer lists have expired or were
    // removed there: their old verdict is void, and the next push sends them
    // again.
    $state->excluded = $this->syncStore->markMissing($state->feedId, $state->started);
    $this->complete($state);
    return TRUE;
  }

  /**
   * Derives a status and issue list from a ProductStatus message.
   *
   * @param array<string, mixed> $product_status
   *   The ProductStatus.
   *
   * @return array{status: string, issues: list<array{severity: string, code: string, attribute: string, description: string, countries: string}>}
   *   The status and Google's issues.
   */
  public static function googleStatus(array $product_status): array {
    $issues = [];
    $severities = [];
    foreach ((array) ($product_status['itemLevelIssues'] ?? []) as $issue) {
      if (!is_array($issue)) {
        continue;
      }
      $severity = (string) ($issue['severity'] ?? 'SEVERITY_UNSPECIFIED');
      $severities[$severity] = TRUE;
      $issues[] = [
        'severity' => $severity,
        'code' => mb_substr((string) ($issue['code'] ?? ''), 0, 100),
        'attribute' => mb_substr((string) ($issue['attribute'] ?? ''), 0, 100),
        'description' => mb_substr(strip_tags((string) ($issue['description'] ?? '')), 0, 500),
        'countries' => implode(', ', array_map('strval', (array) ($issue['applicableCountries'] ?? []))),
      ];
    }
    $approved = FALSE;
    $pending = FALSE;
    foreach ((array) ($product_status['destinationStatuses'] ?? []) as $destination) {
      $approved = $approved || !empty($destination['approvedCountries']);
      $pending = $pending || !empty($destination['pendingCountries']);
    }
    $status = match (TRUE) {
      isset($severities['DISAPPROVED']) => SyncStore::GOOGLE_DISAPPROVED,
      isset($severities['DEMOTED']) => SyncStore::GOOGLE_LIMITED,
      !$approved && $pending => SyncStore::GOOGLE_PENDING,
      default => SyncStore::GOOGLE_APPROVED,
    };
    return ['status' => $status, 'issues' => $issues];
  }

  /**
   * Pushes a chunk's eligible items, skipping unchanged payloads.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param \Drupal\commerce_merchant_feed\Run\RunState $state
   *   The run.
   * @param \Drupal\commerce_merchant_feed\Feed\BuildResult[] $results
   *   The chunk's build results.
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   */
  protected function pushResults(MerchantFeedInterface $feed, RunState $state, array $results): void {
    $credentials = $this->credentialsLoader->load($feed->getCredentialsKeyId());
    $data_source = $feed->getDataSourceName();
    $account = $feed->getMerchantAccountId();
    $rows = $this->syncStore->loadMultiple($state->feedId, array_map(static fn (BuildResult $result): int => $result->variationId, $results));
    $now = $this->time->getCurrentTime();

    $inputs = [];
    $meta = [];
    $unchanged = [];
    $stale = [];
    $moved = [];
    $kept = [];
    foreach ($results as $result) {
      if (!$result->isIncluded() || $result->item === NULL) {
        if (PushPolicy::keepsProduct($result)) {
          // Could not be built this time; keep what Google has.
          $kept[] = $result->variationId;
        }
        // Otherwise not touched: the sweep deletes it if it was pushed.
        continue;
      }
      $payload = $this->mapper->map($result->item, $feed);
      $hash = ProductInputMapper::hash($payload, $data_source);
      $name = MerchantApiClient::productInputName($account, $feed->getGoogleContentLanguage(), $feed->getFeedLabel(), (string) $payload['offerId']);
      $row = $rows[$result->variationId] ?? NULL;
      if ($row && $row->name !== $name) {
        // The offer ID, language or feed label changed: the old product is
        // orphaned unless deleted.
        $stale[$result->variationId] = [
          'name' => (string) $row->name,
          'data_source' => (string) $row->data_source,
        ];
      }
      elseif ($row && $row->data_source !== $data_source) {
        // The feed moved to another data source. Google keeps a product while
        // any source holds an input for it, so the copy in the old source,
        // with its old price and availability, goes once the new one is in.
        $moved[$result->variationId] = [
          'name' => (string) $row->name,
          'data_source' => (string) $row->data_source,
        ];
      }
      if (!$state->force && $row && PushPolicy::isCurrent($row, $hash, $name, $feed, $now)) {
        $unchanged[] = $result->variationId;
        continue;
      }
      $inputs[$result->variationId] = $payload;
      $meta[$result->variationId] = ['name' => $name, 'hash' => $hash, 'sku' => $result->sku];
    }

    $this->syncStore->touch($state->feedId, array_merge($unchanged, $kept), $state->runId);
    $state->unchanged += count($unchanged);

    if ($stale) {
      $shared = $this->syncStore->keepShared($state->feedId, $stale, array_keys($stale));
      foreach ($this->apiClient->deleteProductInputs($credentials, array_diff_key($stale, $shared)) as $key => $deletion) {
        if (!$deletion->isSuccess()) {
          // The row is about to take the new name; remember the old one so
          // later sweeps retry the delete instead of leaving two copies.
          $this->syncStore->addOrphan($state->feedId, $stale[$key]['name'], $stale[$key]['data_source'], $deletion->error, $now);
          $this->logger->warning('Merchant feed %feed could not delete the renamed product @name; it will be retried: @error', [
            '%feed' => $state->feedId,
            '@name' => $stale[$key]['name'],
            '@error' => $deletion->error,
          ]);
        }
      }
    }
    if (!$inputs) {
      return;
    }

    $retry = FALSE;
    $retry_after = 0;
    $arrived = [];
    foreach ($this->apiClient->insertProductInputs($credentials, $data_source, $inputs) as $key => $api_result) {
      $variation_id = (int) $key;
      if ($api_result->isSuccess()) {
        $this->syncStore->save($state->feedId, $variation_id, $meta[$key]['name'], $data_source, $meta[$key]['hash'], SyncStore::SYNCED, '', $state->runId, $now);
        $state->pushed++;
        if (isset($moved[$key])) {
          $arrived[$key] = $moved[$key];
        }
      }
      elseif ($api_result->isRetryable()) {
        $retry = TRUE;
        $retry_after = max($retry_after, $api_result->retryAfter);
      }
      else {
        // A product the new data source refused stays recorded in the old
        // one, where its copy still is, so a refusal never deletes it.
        $this->syncStore->save($state->feedId, $variation_id, $meta[$key]['name'], $moved[$key]['data_source'] ?? $data_source, '', SyncStore::FAILED, $api_result->error, $state->runId, $now);
        $state->failed++;
        $this->logger->warning('Merchant feed %feed: Google refused SKU @sku (HTTP @status): @error', [
          '%feed' => $state->feedId,
          '@sku' => $meta[$key]['sku'],
          '@status' => $api_result->status,
          '@error' => $api_result->error,
        ]);
      }
    }
    $this->deleteOldCopies($state->feedId, $credentials, $arrived, $now);
    if ($retry) {
      $this->saveState($state);
      throw new RetryLaterException(max(60, $retry_after), 'The Merchant API kept answering 429 or a server error; the chunk will be retried.');
    }
  }

  /**
   * Deletes the copies left in a data source the feed moved away from.
   *
   * Called once each product is in the new data source. A failed delete is
   * kept as an orphan and retried by later sweeps.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param array<array-key, array{name: string, data_source: string}> $copies
   *   The old copies, keyed by variation ID.
   * @param int $now
   *   The current time.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *
   * @internal
   *   Shared with the change sync.
   */
  public function deleteOldCopies(string $feed_id, array $credentials, array $copies, int $now): void {
    if (!$copies) {
      return;
    }
    $shared = $this->syncStore->keepShared($feed_id, $copies, array_keys($copies));
    foreach ($this->apiClient->deleteProductInputs($credentials, array_diff_key($copies, $shared)) as $key => $deletion) {
      if (!$deletion->isSuccess()) {
        $this->syncStore->addOrphan($feed_id, $copies[$key]['name'], $copies[$key]['data_source'], $deletion->error, $now);
      }
    }
  }

  /**
   * Opens the temporary files of a generation run and writes their headers.
   *
   * @return array<string, string>
   *   Temporary URIs keyed by format plugin ID.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the directory cannot be written.
   */
  protected function openFiles(MerchantFeedInterface $feed, RunState $state, BuildContext $context): array {
    $directory = $feed->getFileDirectory();
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new FeedConfigurationException(sprintf('The feed directory %s cannot be created or written.', $directory));
    }
    $part_directory = $this->partDirectory($feed);
    // Leftovers of runs that died without cleaning up.
    foreach ($this->fileSystem->scanDirectory($part_directory, '/^\..+\.part$/', ['recurse' => FALSE]) as $file) {
      $this->fileSystem->delete($file->uri);
    }
    $files = [];
    $suffix = strtr($state->runId, '+/=', '-_.');
    foreach ($feed->getFormats() as $format_id) {
      if (!$this->formatManager->hasDefinition($format_id)) {
        throw new FeedConfigurationException(sprintf('The feed format "%s" is not available.', $format_id));
      }
      $format = $this->formatManager->createInstance($format_id);
      assert($format instanceof FeedFormatInterface);
      $temporary = $part_directory . '/.' . $format->getFilename() . '.' . $suffix . '.part';
      if (file_put_contents($temporary, $format->header($context->feedContext)) === FALSE) {
        throw new FeedConfigurationException(sprintf('The feed file %s cannot be written.', $temporary));
      }
      $files[$format_id] = $temporary;
    }
    return $files;
  }

  /**
   * Returns where a run writes its part files.
   *
   * Next to the published file on local file systems, so publishing is a
   * rename. Object stores (S3 and the like) rewrite a whole object on every
   * append, so there the part files go to temporary:// and are copied once
   * at the end.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the temporary directory cannot be written.
   */
  protected function partDirectory(MerchantFeedInterface $feed): string {
    if ($this->streamWrapperManager->getViaScheme($feed->getFileScheme()) instanceof LocalStream) {
      return $feed->getFileDirectory();
    }
    $directory = 'temporary://commerce_merchant_feed/' . $feed->id();
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new FeedConfigurationException(sprintf('The directory %s cannot be created or written.', $directory));
    }
    return $directory;
  }

  /**
   * Appends a chunk's included items to every temporary file.
   *
   * @param \Drupal\commerce_merchant_feed\Run\RunState $state
   *   The run.
   * @param \Drupal\commerce_merchant_feed\Feed\BuildResult[] $results
   *   The chunk's results.
   * @param \Drupal\commerce_merchant_feed\Feed\BuildContext $context
   *   The build context.
   * @param array<int, array<string, true>> $gaps
   *   Per variation, the formats it lacks a required attribute for.
   */
  protected function appendItems(RunState $state, array $results, BuildContext $context, array $gaps = []): void {
    foreach ($state->files as $format_id => $temporary) {
      $format = $this->formatManager->createInstance($format_id);
      assert($format instanceof FeedFormatInterface);
      $chunk = '';
      foreach ($results as $result) {
        if ($result->item !== NULL && empty($gaps[$result->variationId][$format_id])) {
          $chunk .= $format->item($result->item, $context->feedContext);
        }
      }
      $this->write($temporary, $chunk);
    }
  }

  /**
   * Appends text to a file.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the write fails, so the run aborts instead of publishing a
   *   truncated feed.
   */
  protected function write(string $uri, string $text): void {
    if ($text === '') {
      return;
    }
    if (file_put_contents($uri, $text, FILE_APPEND) === FALSE) {
      throw new FeedConfigurationException(sprintf('Writing to %s failed.', $uri));
    }
  }

  /**
   * Records a finished run and clears its state.
   *
   * @param \Drupal\commerce_merchant_feed\Run\RunState $state
   *   The run.
   * @param string $error
   *   Why the run counts as failed although its items were all processed
   *   (a refused sweep); its issues still become the report.
   */
  protected function complete(RunState $state, string $error = ''): void {
    $now = $this->time->getCurrentTime();
    $this->summaries()->set($state->feedId . ':' . $state->pipeline, $this->summarize($state, $error === '', $error, $now));
    $this->runs()->delete($state->feedId . ':' . $state->pipeline);
    $this->offerClaims->delete($state->feedId, $state->runId);
    unset($this->contexts[$state->runId]);
    $this->cacheTagsInvalidator->invalidateTags([self::statusCacheTag($state->feedId)]);

    if (!in_array($state->pipeline, [self::PIPELINE_PURGE, self::PIPELINE_STATUS], TRUE)) {
      // This run's issues become the report; keep those of runs in progress.
      $keep = [$state->runId];
      foreach ([self::PIPELINE_GENERATE, self::PIPELINE_VALIDATE, self::PIPELINE_PUSH] as $pipeline) {
        $other = $this->getState($state->feedId, $pipeline);
        if ($other) {
          $keep[] = $other->runId;
        }
      }
      $this->issueStore->prune($state->feedId, $keep);
      $this->summaries()->set($state->feedId . ':report', $state->runId);
    }

    if ($error === '' && in_array($state->pipeline, [self::PIPELINE_PUSH, self::PIPELINE_PURGE], TRUE)) {
      // Merchant Center now matches the catalog within the limit again.
      $this->summaries()->delete($state->feedId . ':change_deleted');
    }

    unset($this->loggedFailures[$state->runId]);
    if ($error !== '') {
      $this->logger->error('Merchant feed %feed: @pipeline stopped: @reason', [
        '%feed' => $state->feedId,
        '@pipeline' => $state->pipeline,
        '@reason' => $error,
      ]);
      return;
    }
    $this->logger->info('Merchant feed %feed: @pipeline finished. @included items included, @excluded excluded, @warnings warnings, @pushed pushed, @unchanged unchanged, @failed refused, @deleted deleted.', [
      '%feed' => $state->feedId,
      '@pipeline' => $state->pipeline,
      '@included' => $state->included,
      '@excluded' => $state->excluded,
      '@warnings' => $state->warnings,
      '@pushed' => $state->pushed,
      '@unchanged' => $state->unchanged,
      '@failed' => $state->failed,
      '@deleted' => $state->deleted,
    ]);
  }

  /**
   * Ends a run that cannot continue, keeping the published files intact.
   */
  protected function abort(RunState $state, string $reason): void {
    $this->deleteTemporaryFiles($state);
    $this->issueStore->delete($state->feedId, $state->runId);
    $this->offerClaims->delete($state->feedId, $state->runId);
    $this->summaries()->set($state->feedId . ':' . $state->pipeline, $this->summarize($state, FALSE, $reason, $this->time->getCurrentTime()));
    $this->runs()->delete($state->feedId . ':' . $state->pipeline);
    unset($this->contexts[$state->runId]);
    $this->cacheTagsInvalidator->invalidateTags([self::statusCacheTag($state->feedId)]);
    $this->logger->error('Merchant feed %feed: @pipeline stopped: @reason', [
      '%feed' => $state->feedId,
      '@pipeline' => $state->pipeline,
      '@reason' => $reason,
    ]);
  }

  /**
   * Builds a run summary.
   *
   * @return array<string, mixed>
   *   The summary.
   */
  protected function summarize(RunState $state, bool $success, string $error, int $now): array {
    $previous = $this->getSummary($state->feedId, $state->pipeline) ?? [];
    return [
      'run_id' => $state->runId,
      'started' => $state->started,
      'finished' => $now,
      'success' => $success,
      'error' => $error,
      'processed' => $state->processed,
      'included' => $state->included,
      'excluded' => $state->excluded,
      'warnings' => $state->warnings,
      'pushed' => $state->pushed,
      'unchanged' => $state->unchanged,
      'failed' => $state->failed,
      'deleted' => $state->deleted,
      'last_success' => $success ? $now : (int) ($previous['last_success'] ?? 0),
      // Items in the files published last, which the next generation is
      // held to (see checkPublication()).
      'published' => $success && $state->pipeline === self::PIPELINE_GENERATE ? $state->included : (int) ($previous['published'] ?? 0),
    ];
  }

  /**
   * Builds the query selecting a feed's candidate variations after an ID.
   */
  protected function variationQuery(MerchantFeedInterface $feed, StoreInterface $store, int $after_id): QueryInterface {
    // Access is checked per item as the anonymous user; the query only
    // narrows candidates cheaply.
    $query = $this->entityTypeManager->getStorage('commerce_product_variation')->getQuery()
      ->accessCheck(FALSE)
      ->condition('variation_id', $after_id, '>')
      ->condition('status', 1)
      ->condition('product_id.entity.status', 1)
      ->condition('product_id.entity.stores', $store->id())
      ->sort('variation_id');
    if ($feed->getProductTypes()) {
      $query->condition('product_id.entity.type', $feed->getProductTypes(), 'IN');
    }
    return $query;
  }

  /**
   * Deletes a run's temporary files.
   */
  protected function deleteTemporaryFiles(RunState $state): void {
    foreach ($state->files as $temporary) {
      if (file_exists($temporary)) {
        $this->fileSystem->delete($temporary);
      }
    }
  }

  /**
   * Saves a run state.
   */
  protected function saveState(RunState $state): void {
    $state->updated = $this->time->getCurrentTime();
    $this->runs()->set($state->feedId . ':' . $state->pipeline, $state->toArray());
    $this->cacheTagsInvalidator->invalidateTags([self::statusCacheTag($state->feedId)]);
  }

  /**
   * Acquires the feed pipeline lock, waiting briefly for another process.
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   */
  protected function acquire(string $feed_id, string $pipeline): void {
    $name = 'commerce_merchant_feed:' . $feed_id . ':' . $pipeline;
    if (!$this->lock->acquire($name, self::LOCK_TIMEOUT)) {
      $this->lock->wait($name, 30);
      if (!$this->lock->acquire($name, self::LOCK_TIMEOUT)) {
        throw new RetryLaterException(60, sprintf('Another process is working on the %s run of merchant feed %s.', $pipeline, $feed_id));
      }
    }
    $this->lockTaken[$name] = time();
  }

  /**
   * Extends the held lock while a slow chunk works through its items.
   *
   * Taking a lock this request already holds renews its timeout, so a batch
   * of slow ERP-backed prices cannot outlive the lock and let a second
   * process start the same chunk.
   */
  protected function renewLock(string $feed_id, string $pipeline): void {
    $name = 'commerce_merchant_feed:' . $feed_id . ':' . $pipeline;
    if (isset($this->lockTaken[$name]) && time() - $this->lockTaken[$name] >= self::LOCK_RENEW_AFTER) {
      $this->lock->acquire($name, self::LOCK_TIMEOUT);
      $this->lockTaken[$name] = time();
    }
  }

  /**
   * Releases the feed pipeline lock.
   */
  protected function release(string $feed_id, string $pipeline): void {
    $name = 'commerce_merchant_feed:' . $feed_id . ':' . $pipeline;
    unset($this->lockTaken[$name]);
    $this->lock->release($name);
  }

  /**
   * Fails unless the Merchant API settings are complete.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   */
  protected function assertApiConfigured(MerchantFeedInterface $feed): void {
    if (!$feed->isMerchantApiEnabled()) {
      throw new FeedConfigurationException(sprintf('Merchant feed "%s" does not push to the Merchant API.', $feed->id()));
    }
    if ($feed->getDataSourceName() === '') {
      throw new FeedConfigurationException(sprintf('Merchant feed "%s" has no Merchant Center account or data source ID.', $feed->id()));
    }
    $this->credentialsLoader->load($feed->getCredentialsKeyId());
  }

  /**
   * Fails on an unknown pipeline name.
   */
  protected function assertPipeline(string $pipeline): void {
    if (!in_array($pipeline, self::PIPELINES, TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown merchant feed pipeline "%s".', $pipeline));
    }
  }

  /**
   * Returns the run state store.
   */
  protected function runs(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('commerce_merchant_feed.run');
  }

  /**
   * Returns the run summary store.
   */
  protected function summaries(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('commerce_merchant_feed.status');
  }

}

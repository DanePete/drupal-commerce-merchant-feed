<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Feed\ItemBuilder;
use Drupal\commerce_merchant_feed\MerchantApi\ApiException;
use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\MerchantApi\ProductInputMapper;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Psr\Log\LoggerInterface;

/**
 * Pushes products to the Merchant API soon after they are saved.
 *
 * Saving a variation or product marks its variations (ChangeTracker). One
 * queue item per feed then works through the marks in batches, sending what
 * changed and deleting what is no longer eligible, so a price change reaches
 * Google within a cron run instead of at the next full push. Full pushes still
 * run on their interval and catch what no save announces (stock levels,
 * scheduled price lists). A mark is cleared only if it was not renewed while
 * it was being processed.
 */
class ChangeSync {

  /**
   * Constructs the change sync.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_merchant_feed\Feed\ItemBuilder $itemBuilder
   *   The item builder.
   * @param \Drupal\commerce_merchant_feed\Run\SyncStore $syncStore
   *   The sync store.
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner, to see whether a full push is in progress.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient $apiClient
   *   The Merchant API client.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader $credentialsLoader
   *   The credentials loader.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\ProductInputMapper $mapper
   *   The ProductInput mapper.
   * @param \Drupal\commerce_merchant_feed\Run\ChangeTracker $tracker
   *   The change tracker.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger.
   */
  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ItemBuilder $itemBuilder,
    protected SyncStore $syncStore,
    protected FeedRunner $runner,
    protected MerchantApiClient $apiClient,
    protected CredentialsLoader $credentialsLoader,
    protected ProductInputMapper $mapper,
    protected ChangeTracker $tracker,
    protected LockBackendInterface $lock,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Processes one batch of a feed's marks.
   *
   * @return bool
   *   TRUE when no marks remain (the queue item is done).
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   *   When Google asks to retry; the marks stay.
   */
  public function process(string $feed_id): bool {
    $feed = $this->entityTypeManager->getStorage('commerce_merchant_feed')->load($feed_id);
    if (!$feed instanceof MerchantFeedInterface || !$feed->status() || !$feed->isMerchantApiEnabled() || !$feed->isPushOnSave()) {
      $this->tracker->deleteFeed($feed_id);
      return TRUE;
    }
    // The same lock as full pushes: the two never interleave.
    $lock = 'commerce_merchant_feed:' . $feed_id . ':' . FeedRunner::PIPELINE_PUSH;
    if (!$this->lock->acquire($lock, 900.0)) {
      throw new RetryLaterException(60, sprintf('A push of merchant feed %s is in progress.', $feed_id));
    }
    try {
      $started = $this->time->getCurrentTime();
      $marks = $this->database->select(ChangeTracker::TABLE, 'd')
        ->fields('d', ['variation_id', 'changed'])
        ->condition('d.feed', $feed_id)
        ->orderBy('d.changed')
        ->orderBy('d.variation_id')
        ->range(0, $feed->getBatchSize())
        ->execute()
        ->fetchAllKeyed();
      if (!$marks) {
        $this->tracker->clearQueued($feed_id);
        return TRUE;
      }
      try {
        $this->sync($feed, array_map('intval', array_keys($marks)));
      }
      catch (RetryLaterException $e) {
        // The queue item stays, delayed.
        throw $e;
      }
      catch (FeedConfigurationException | ApiException $e) {
        if ($e instanceof ApiException && $e->retryable) {
          throw new RetryLaterException(max(60, $e->retryAfter), $e->getMessage());
        }
        // Configuration errors are reported by full pushes and the status
        // report; keep the marks for when it is fixed.
        $this->logger->error('Merchant feed %feed: syncing saved products failed: @reason', [
          '%feed' => $feed_id,
          '@reason' => $e->getMessage(),
        ]);
        $this->tracker->clearQueued($feed_id);
        return TRUE;
      }
      catch (\Throwable $e) {
        // The worker logs it and the queue item is gone; without the flag
        // cleared, no later save or cron run would queue these marks again.
        $this->tracker->clearQueued($feed_id);
        throw $e;
      }
      // Clear only marks not renewed by a save during this batch.
      $this->database->delete(ChangeTracker::TABLE)
        ->condition('feed', $feed_id)
        ->condition('variation_id', array_keys($marks), 'IN')
        ->condition('changed', $started, '<=')
        ->execute();
      return FALSE;
    }
    finally {
      $this->lock->release($lock);
    }
  }

  /**
   * Sends changed items and deletes ineligible ones.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param int[] $variation_ids
   *   The marked variation IDs.
   *
   * @throws \Drupal\commerce_merchant_feed\Run\RetryLaterException
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   */
  protected function sync(MerchantFeedInterface $feed, array $variation_ids): void {
    $feed_id = (string) $feed->id();
    $credentials = $this->credentialsLoader->load($feed->getCredentialsKeyId());
    $data_source = $feed->getDataSourceName();
    $context = $this->itemBuilder->prepare($feed);
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $variations = $storage->loadMultiple($variation_ids);
    $rows = $this->syncStore->loadMultiple($feed_id, $variation_ids);
    // Rows written now count as seen by a full push in progress, so its
    // sweep does not delete what this sync just sent.
    $active = $this->runner->getState($feed_id, FeedRunner::PIPELINE_PUSH);
    $now = $this->time->getCurrentTime();

    $inputs = [];
    $meta = [];
    $deletions = [];
    $renamed = [];
    $moved = [];
    // Lowest first, so of two variations with one item ID the lower keeps it,
    // as in full runs (OfferClaims).
    sort($variation_ids);
    $claimed = [];
    foreach ($variation_ids as $variation_id) {
      $variation = $variations[$variation_id] ?? NULL;
      $row = $rows[$variation_id] ?? NULL;
      try {
        $result = $variation instanceof ProductVariationInterface ? $this->itemBuilder->build($variation, $context) : NULL;
      }
      catch (\Throwable $e) {
        // Leave this product alone; the next full push records the issue.
        $this->logger->error('Merchant feed %feed: building variation @id failed with @class in @file line @line.', [
          '%feed' => $feed_id,
          '@id' => $variation_id,
          '@class' => get_class($e),
          '@file' => basename($e->getFile()),
          '@line' => $e->getLine(),
        ]);
        continue;
      }
      if ($result === NULL || $result->item === NULL) {
        if ($row && ($result === NULL || !PushPolicy::keepsProduct($result))) {
          $deletions[$variation_id] = ['name' => (string) $row->name, 'data_source' => (string) $row->data_source];
        }
        continue;
      }
      $payload = $this->mapper->map($result->item, $feed);
      $hash = ProductInputMapper::hash($payload, $data_source);
      $name = MerchantApiClient::productInputName($feed->getMerchantAccountId(), $feed->getGoogleContentLanguage(), $feed->getFeedLabel(), (string) $payload['offerId']);
      if (($claimed[$name] ?? $variation_id) !== $variation_id || $this->syncStore->heldBelow($feed_id, $name, $variation_id)) {
        // A lower variation has this item ID, pushed or earlier in this
        // batch: this one is never sent, and its own copy, if any, goes
        // (keepShared() keeps the product the lower one holds).
        if ($row) {
          $deletions[$variation_id] = ['name' => (string) $row->name, 'data_source' => (string) $row->data_source];
        }
        continue;
      }
      $claimed[$name] = $variation_id;
      if ($row && $row->name !== $name) {
        $deletions[$variation_id] = ['name' => (string) $row->name, 'data_source' => (string) $row->data_source];
        $renamed[$variation_id] = TRUE;
      }
      elseif ($row && $row->data_source !== $data_source) {
        // Moved to another data source: the old copy goes once the new one
        // is in (FeedRunner::deleteOldCopies()).
        $moved[$variation_id] = ['name' => (string) $row->name, 'data_source' => (string) $row->data_source];
      }
      if ($row && PushPolicy::isCurrent($row, $hash, $name, $feed, $now)) {
        continue;
      }
      $inputs[$variation_id] = $payload;
      $meta[$variation_id] = [
        'name' => $name,
        'hash' => $hash,
        'sku' => $result->sku,
        'seen' => $active ? $active->runId : ($row ? (string) $row->seen_run : ''),
      ];
    }

    // The same deletion limit as full pushes: a save that empties the catalog
    // (an import gone wrong) must not delete it from Merchant Center. The
    // limit spans every batch since the last full push, or an import saved
    // in batches smaller than the limit would empty it all the same. The
    // products stay; a full push reports and refuses the same way.
    $removals = array_diff_key($deletions, $renamed);
    $already = $this->runner->getChangeDeletions($feed_id);
    $limit = $feed->getDeletionLimit($this->syncStore->count($feed_id) + $already);
    if ($removals && $already + count($removals) > $limit) {
      $this->logger->error('Merchant feed %feed: saved products would delete @count more products from Merchant Center after @already since the last push, more than the limit of @limit; these were not deleted. Run a push to see why they left the feed.', [
        '%feed' => $feed_id,
        '@count' => count($removals),
        '@already' => $already,
        '@limit' => $limit,
      ]);
      $deletions = array_intersect_key($deletions, $renamed);
      $removals = [];
    }

    $retry = FALSE;
    $retry_after = 0;
    if ($deletions) {
      // An offer another variation shares stays; only this row goes.
      $shared = $this->syncStore->keepShared($feed_id, $deletions, array_keys($deletions));
      if ($shared) {
        $this->tracker->markChanged(array_values($shared));
      }
      $deleted = array_keys(array_diff_key($shared, $inputs));
      $removed = 0;
      foreach ($this->apiClient->deleteProductInputs($credentials, array_diff_key($deletions, $shared)) as $variation_id => $deletion) {
        if ($deletion->isSuccess()) {
          if (!isset($inputs[$variation_id])) {
            $deleted[] = (int) $variation_id;
          }
          if (isset($removals[$variation_id])) {
            $removed++;
          }
        }
        elseif ($deletion->isRetryable()) {
          $retry = TRUE;
          $retry_after = max($retry_after, $deletion->retryAfter);
        }
        elseif (isset($renamed[$variation_id])) {
          // The row takes the new name below; keep the old one for retries.
          $this->syncStore->addOrphan($feed_id, $deletions[$variation_id]['name'], $deletions[$variation_id]['data_source'], $deletion->error, $now);
        }
      }
      $this->syncStore->delete($feed_id, $deleted);
      $this->runner->addChangeDeletions($feed_id, $removed);
    }
    if ($inputs) {
      $arrived = [];
      foreach ($this->apiClient->insertProductInputs($credentials, $data_source, $inputs) as $variation_id => $api_result) {
        $entry = $meta[$variation_id];
        if ($api_result->isSuccess()) {
          $this->syncStore->save($feed_id, (int) $variation_id, $entry['name'], $data_source, $entry['hash'], SyncStore::SYNCED, '', $entry['seen'], $now);
          if (isset($moved[$variation_id])) {
            $arrived[$variation_id] = $moved[$variation_id];
          }
        }
        elseif ($api_result->isRetryable()) {
          $retry = TRUE;
          $retry_after = max($retry_after, $api_result->retryAfter);
        }
        else {
          // Still recorded in the old data source, where its copy is.
          $this->syncStore->save($feed_id, (int) $variation_id, $entry['name'], $moved[$variation_id]['data_source'] ?? $data_source, '', SyncStore::FAILED, $api_result->error, $entry['seen'], $now);
          $this->logger->warning('Merchant feed %feed: Google refused SKU @sku (HTTP @status): @error', [
            '%feed' => $feed_id,
            '@sku' => $entry['sku'],
            '@status' => $api_result->status,
            '@error' => $api_result->error,
          ]);
        }
      }
      $this->runner->deleteOldCopies($feed_id, $credentials, $arrived, $now);
    }
    $storage->resetCache($variation_ids);
    if ($retry) {
      throw new RetryLaterException(max(60, $retry_after), 'The Merchant API asked to retry the change sync later.');
    }
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Queue\QueueFactory;

/**
 * Records which variations were saved since their last push.
 *
 * Kept apart from ChangeSync so that saving a product builds only this light
 * service, never the HTTP client and the rest of the push machinery.
 *
 * Marks live in a table written with a merge, so concurrent saves never lose
 * one. Each feed gets at most one queue item at a time, guarded by a flag.
 */
class ChangeTracker {

  /**
   * The table of pending marks.
   */
  public const TABLE = 'commerce_merchant_feed_dirty';

  /**
   * The queue item pipeline name for change syncs.
   */
  public const PIPELINE = 'sync';

  /**
   * Feeds that push on save, cached for the request.
   *
   * @var array<string, \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface>|null
   */
  protected ?array $feeds = NULL;

  /**
   * Constructs the tracker.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValueFactory
   *   The key-value factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected QueueFactory $queueFactory,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Marks variations as changed for every feed that pushes on save.
   *
   * @param int[] $variation_ids
   *   The variation IDs.
   */
  public function markChanged(array $variation_ids): void {
    $variation_ids = array_values(array_unique(array_filter(array_map('intval', $variation_ids))));
    if (!$variation_ids) {
      return;
    }
    $now = $this->time->getCurrentTime();
    foreach ($this->feeds() as $feed_id => $feed) {
      foreach ($variation_ids as $variation_id) {
        $this->database->merge(self::TABLE)
          ->keys(['feed' => $feed_id, 'variation_id' => $variation_id])
          ->fields(['changed' => $now])
          ->execute();
      }
      $this->ensureQueued($feed_id);
    }
  }

  /**
   * Queues the feed's change sync unless it is already queued.
   */
  public function ensureQueued(string $feed_id): void {
    if ($this->flags()->setIfNotExists($feed_id . ':sync_queued', $this->time->getCurrentTime())) {
      $this->queueFactory->get(FeedRunner::QUEUE)->createItem([
        'feed' => $feed_id,
        'pipeline' => self::PIPELINE,
        'run_id' => '',
      ]);
    }
  }

  /**
   * Returns how many marks a feed has pending.
   */
  public function pending(string $feed_id): int {
    return (int) $this->database->select(self::TABLE, 'd')
      ->condition('d.feed', $feed_id)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Queues the sync of every feed with marks but no queue item.
   *
   * A safety net for cron, in case a mark was written just as the previous
   * queue item finished.
   */
  public function requeueStranded(): void {
    $feed_ids = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['feed'])
      ->distinct()
      ->execute()
      ->fetchCol();
    foreach ($feed_ids as $feed_id) {
      $this->ensureQueued((string) $feed_id);
    }
  }

  /**
   * Forgets a feed's marks and queue flag.
   */
  public function deleteFeed(string $feed_id): void {
    $this->database->delete(self::TABLE)->condition('feed', $feed_id)->execute();
    $this->flags()->delete($feed_id . ':sync_queued');
  }

  /**
   * Returns the feeds that push on save.
   *
   * @return array<string, \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface>
   *   The feeds, keyed by ID.
   */
  protected function feeds(): array {
    if ($this->feeds === NULL) {
      $this->feeds = [];
      foreach ($this->entityTypeManager->getStorage('commerce_merchant_feed')->loadMultiple() as $feed) {
        if ($feed instanceof MerchantFeedInterface && $feed->status() && $feed->isMerchantApiEnabled() && $feed->isPushOnSave()) {
          $this->feeds[(string) $feed->id()] = $feed;
        }
      }
    }
    return $this->feeds;
  }

  /**
   * Forgets the cached feed list, after a feed is saved or deleted.
   */
  public function resetFeeds(): void {
    $this->feeds = NULL;
  }

  /**
   * Returns the key-value store holding the queue flags.
   */
  protected function flags(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('commerce_merchant_feed.run');
  }

  /**
   * Clears the queue flag once a feed's sync queue item is done.
   */
  public function clearQueued(string $feed_id): void {
    $this->flags()->delete($feed_id . ':sync_queued');
  }

}

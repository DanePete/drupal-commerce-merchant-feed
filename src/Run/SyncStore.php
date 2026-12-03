<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\Core\Database\Connection;

/**
 * Remembers what each feed pushed to the Merchant API, per variation.
 */
class SyncStore {

  /**
   * The sync table.
   */
  public const TABLE = 'commerce_merchant_feed_sync';

  /**
   * Status: Google accepted the last payload.
   */
  public const SYNCED = 'synced';

  /**
   * Status: Google refused the last payload.
   */
  public const FAILED = 'failed';

  /**
   * Status: deleting the product failed; retried on the next sweep.
   */
  public const DELETE_FAILED = 'delete_failed';

  /**
   * Google status: listed everywhere it was submitted.
   */
  public const GOOGLE_APPROVED = 'approved';

  /**
   * Google status: shown with reduced visibility (demoted).
   */
  public const GOOGLE_LIMITED = 'limited';

  /**
   * Google status: not shown.
   */
  public const GOOGLE_DISAPPROVED = 'disapproved';

  /**
   * Google status: still under review.
   */
  public const GOOGLE_PENDING = 'pending';

  /**
   * Google status: no longer listed by Merchant Center.
   *
   * Expired, or removed there; the next push sends it again.
   */
  public const GOOGLE_MISSING = 'missing';

  /**
   * The table of products left under an old name after a failed delete.
   */
  public const ORPHAN_TABLE = 'commerce_merchant_feed_orphan';

  /**
   * Google expires a product this long after it was last sent.
   */
  public const GOOGLE_EXPIRY = 30 * 86400;

  /**
   * Constructs the store.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(protected Connection $database) {}

  /**
   * Loads the rows for some variations.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param int[] $variation_ids
   *   The variation IDs.
   *
   * @return array<int, object>
   *   Rows keyed by variation ID.
   */
  public function loadMultiple(string $feed_id, array $variation_ids): array {
    if (!$variation_ids) {
      return [];
    }
    return $this->database->select(self::TABLE, 's')
      ->fields('s')
      ->condition('s.feed', $feed_id)
      ->condition('s.variation_id', array_values($variation_ids), 'IN')
      ->execute()
      ->fetchAllAssoc('variation_id');
  }

  /**
   * Records an accepted or refused push.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param int $variation_id
   *   The variation ID.
   * @param string $name
   *   The productInput resource name.
   * @param string $data_source
   *   The data source name.
   * @param string $hash
   *   The payload hash, or '' when Google refused it, so it is resent.
   * @param string $status
   *   One of the status constants.
   * @param string $message
   *   The API error, if any.
   * @param string $run_id
   *   The run that saw the variation.
   * @param int $time
   *   The current time.
   */
  public function save(string $feed_id, int $variation_id, string $name, string $data_source, string $hash, string $status, string $message, string $run_id, int $time): void {
    $this->database->merge(self::TABLE)
      ->keys(['feed' => $feed_id, 'variation_id' => $variation_id])
      ->fields([
        'name' => $name,
        'data_source' => $data_source,
        'hash' => $hash,
        'status' => $status,
        'message' => mb_substr($message, 0, 1024),
        'seen_run' => $run_id,
        'changed' => $time,
      ])
      ->execute();
    if ($status === self::SYNCED) {
      // Sent again: "no longer listed" no longer holds.
      $this->database->update(self::TABLE)
        ->fields(['google_status' => ''])
        ->condition('feed', $feed_id)
        ->condition('variation_id', $variation_id)
        ->condition('google_status', self::GOOGLE_MISSING)
        ->execute();
    }
  }

  /**
   * Marks variations as still eligible in a run, without changing their hash.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param int[] $variation_ids
   *   The variation IDs.
   * @param string $run_id
   *   The run ID.
   */
  public function touch(string $feed_id, array $variation_ids, string $run_id): void {
    if (!$variation_ids) {
      return;
    }
    $this->database->update(self::TABLE)
      ->fields(['seen_run' => $run_id])
      ->condition('feed', $feed_id)
      ->condition('variation_id', array_values($variation_ids), 'IN')
      ->execute();
  }

  /**
   * Returns rows the run did not see: pushed products no longer eligible.
   *
   * @return array<int, object>
   *   Rows keyed by variation ID, lowest IDs first.
   */
  public function unseen(string $feed_id, string $run_id, int $limit): array {
    return $this->database->select(self::TABLE, 's')
      ->fields('s')
      ->condition('s.feed', $feed_id)
      ->condition('s.seen_run', $run_id, '<>')
      ->orderBy('s.variation_id')
      ->range(0, $limit)
      ->execute()
      ->fetchAllAssoc('variation_id');
  }

  /**
   * Returns every row of a feed, a page at a time, for a purge.
   *
   * @return array<int, object>
   *   Rows keyed by variation ID.
   */
  public function all(string $feed_id, int $after_id, int $limit): array {
    return $this->database->select(self::TABLE, 's')
      ->fields('s')
      ->condition('s.feed', $feed_id)
      ->condition('s.variation_id', $after_id, '>')
      ->orderBy('s.variation_id')
      ->range(0, $limit)
      ->execute()
      ->fetchAllAssoc('variation_id');
  }

  /**
   * Records Merchant Center's verdicts, matched by product input name.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param array<string, array{status: string, issues: array<int, array<string, string>>, expires?: int}> $statuses
   *   Statuses keyed by productInput name; "expires" is Google's expiry time.
   * @param int $time
   *   The current time.
   *
   * @return int
   *   How many rows matched.
   */
  public function saveGoogleStatuses(string $feed_id, array $statuses, int $time): int {
    $matched = 0;
    foreach ($statuses as $name => $status) {
      $matched += (int) $this->database->update(self::TABLE)
        ->fields([
          'google_status' => $status['status'],
          'google_issues' => json_encode($status['issues'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
          'google_checked' => $time,
          'google_expires' => max(0, (int) ($status['expires'] ?? 0)),
        ])
        ->condition('feed', $feed_id)
        ->condition('name', (string) $name)
        ->execute();
    }
    return $matched;
  }

  /**
   * Marks pushed products a status read did not find in Merchant Center.
   *
   * Their old verdict no longer holds, and they must be sent again. Only
   * products sent before the read started count: cron starts pushes and
   * status reads together, and Google lists a product only once it has
   * processed it, so one sent during the read is not missing.
   *
   * @return int
   *   How many rows were marked.
   */
  public function markMissing(string $feed_id, int $checked_before): int {
    return (int) $this->database->update(self::TABLE)
      ->fields(['google_status' => self::GOOGLE_MISSING, 'google_issues' => '[]', 'google_expires' => 0])
      ->condition('feed', $feed_id)
      ->condition('status', self::SYNCED)
      ->condition('google_checked', $checked_before, '<')
      ->condition('changed', $checked_before, '<=')
      ->execute();
  }

  /**
   * Counts pushed products that expire, or have expired, before a time.
   *
   * Google's own expiry date is used where a status read supplied it, else
   * 30 days after the product was last sent.
   */
  public function countExpiring(string $feed_id, int $before): int {
    $query = $this->database->select(self::TABLE, 's')
      ->condition('s.feed', $feed_id)
      ->condition('s.status', self::SYNCED);
    $known = $query->andConditionGroup()
      ->condition('s.google_expires', 0, '>')
      ->condition('s.google_expires', $before, '<');
    $estimated = $query->andConditionGroup()
      ->condition('s.google_expires', 0)
      ->condition('s.changed', $before - self::GOOGLE_EXPIRY, '<');
    $query->condition($query->orConditionGroup()->condition($known)->condition($estimated));
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Counts a feed's rows, or those a run did not see.
   */
  public function count(string $feed_id, ?string $unseen_by_run = NULL): int {
    $query = $this->database->select(self::TABLE, 's')->condition('s.feed', $feed_id);
    if ($unseen_by_run !== NULL) {
      $query->condition('s.seen_run', $unseen_by_run, '<>');
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Whether a lower variation of the feed holds a product input name.
   *
   * Of two variations with one item ID, the lower keeps it (OfferClaims).
   */
  public function heldBelow(string $feed_id, string $name, int $variation_id): bool {
    return (bool) $this->database->select(self::TABLE, 's')
      ->condition('s.feed', $feed_id)
      ->condition('s.name', $name)
      ->condition('s.status', self::SYNCED)
      ->condition('s.variation_id', $variation_id, '<')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Finds deletions that would take down a product another variation holds.
   *
   * Google trims the spaces around an offer ID and collapses runs of them,
   * so SKUs that differ only in spacing are one product in Merchant Center,
   * held by two rows. Deleting it because one variation left the feed would
   * delete the other's product. The holders are sent again on their next
   * push, in case Google's copy came from the variation that left.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param array<array-key, array{name: string, data_source: string}> $targets
   *   The product inputs about to be deleted.
   * @param array<int|string> $exclude
   *   Variation IDs whose rows do not count as holders: those being deleted
   *   or renamed.
   * @param string|null $seen_run
   *   When set, only rows this push run saw count as holders; the others are
   *   being deleted by the same sweep.
   *
   * @return array<array-key, int>
   *   The holding variation ID, keyed like the targets it keeps.
   */
  public function keepShared(string $feed_id, array $targets, array $exclude, ?string $seen_run = NULL): array {
    if (!$targets) {
      return [];
    }
    $query = $this->database->select(self::TABLE, 's')
      ->fields('s', ['variation_id', 'name', 'data_source'])
      ->condition('s.feed', $feed_id)
      ->condition('s.status', self::SYNCED)
      ->condition('s.name', array_values(array_unique(array_column($targets, 'name'))), 'IN');
    if ($exclude) {
      $query->condition('s.variation_id', array_values(array_map('intval', $exclude)), 'NOT IN');
    }
    if ($seen_run !== NULL) {
      $query->condition('s.seen_run', $seen_run);
    }
    $holders = [];
    foreach ($query->execute() as $row) {
      $holders[$row->name . "\n" . $row->data_source] = (int) $row->variation_id;
    }
    $kept = [];
    foreach ($targets as $key => $target) {
      if (isset($holders[$target['name'] . "\n" . $target['data_source']])) {
        $kept[$key] = $holders[$target['name'] . "\n" . $target['data_source']];
      }
    }
    if ($kept) {
      $this->database->update(self::TABLE)
        ->fields(['hash' => ''])
        ->condition('feed', $feed_id)
        ->condition('variation_id', array_values(array_unique($kept)), 'IN')
        ->execute();
    }
    return $kept;
  }

  /**
   * Remembers a product left in Merchant Center under an old name.
   */
  public function addOrphan(string $feed_id, string $name, string $data_source, string $message, int $time): void {
    $this->database->merge(self::ORPHAN_TABLE)
      ->keys(['feed' => $feed_id, 'name_hash' => hash('sha256', $name)])
      ->fields([
        'name' => $name,
        'data_source' => $data_source,
        'message' => mb_substr($message, 0, 1024),
        'changed' => $time,
      ])
      ->execute();
  }

  /**
   * Returns products left under old names, oldest first.
   *
   * @return array<string, object>
   *   Rows keyed by name.
   */
  public function orphans(string $feed_id, int $limit): array {
    return $this->database->select(self::ORPHAN_TABLE, 'o')
      ->fields('o', ['name', 'data_source', 'message', 'changed'])
      ->condition('o.feed', $feed_id)
      ->orderBy('o.changed')
      ->orderBy('o.name_hash')
      ->range(0, $limit)
      ->execute()
      ->fetchAllAssoc('name');
  }

  /**
   * Forgets products left under old names, once deleted.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string[] $names
   *   The names.
   */
  public function deleteOrphans(string $feed_id, array $names): void {
    if (!$names) {
      return;
    }
    $this->database->delete(self::ORPHAN_TABLE)
      ->condition('feed', $feed_id)
      ->condition('name_hash', array_map(static fn (string $name): string => hash('sha256', $name), array_values($names)), 'IN')
      ->execute();
  }

  /**
   * Counts a feed's pushed products by Merchant Center status.
   *
   * @return array<string, int>
   *   Counts keyed by status; '' for never checked.
   */
  public function googleCounts(string $feed_id): array {
    $query = $this->database->select(self::TABLE, 's')
      ->condition('s.feed', $feed_id)
      ->groupBy('s.google_status');
    $query->addField('s', 'google_status');
    $query->addExpression('COUNT(*)', 'total');
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

  /**
   * Returns pushed products Google disapproved or limited, worst first.
   *
   * @return list<object>
   *   Rows with variation_id, google_status, google_checked and a decoded
   *   "issues" list.
   */
  public function googleProblems(string $feed_id, int $limit): array {
    $rows = $this->database->select(self::TABLE, 's')
      ->fields('s', ['variation_id', 'google_status', 'google_issues', 'google_checked'])
      ->condition('s.feed', $feed_id)
      ->condition('s.google_status', [self::GOOGLE_DISAPPROVED, self::GOOGLE_LIMITED], 'IN')
      ->orderBy('s.google_status')
      ->orderBy('s.variation_id')
      ->range(0, $limit)
      ->execute()
      ->fetchAll();
    foreach ($rows as $row) {
      $issues = json_decode((string) $row->google_issues, TRUE);
      $row->issues = is_array($issues) ? $issues : [];
      unset($row->google_issues);
    }
    return array_values($rows);
  }

  /**
   * Deletes rows.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param int[]|null $variation_ids
   *   The variation IDs, or NULL for every row of the feed.
   */
  public function delete(string $feed_id, ?array $variation_ids = NULL): void {
    $delete = $this->database->delete(self::TABLE)->condition('feed', $feed_id);
    if ($variation_ids === NULL) {
      $this->database->delete(self::ORPHAN_TABLE)->condition('feed', $feed_id)->execute();
    }
    else {
      if (!$variation_ids) {
        return;
      }
      $delete->condition('variation_id', array_values($variation_ids), 'IN');
    }
    $delete->execute();
  }

  /**
   * Counts a feed's rows by status.
   *
   * @return array<string, int>
   *   Counts keyed by status.
   */
  public function counts(string $feed_id): array {
    $query = $this->database->select(self::TABLE, 's')
      ->condition('s.feed', $feed_id)
      ->groupBy('s.status');
    $query->addField('s', 'status');
    $query->addExpression('COUNT(*)', 'total');
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

}

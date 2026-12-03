<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

/**
 * The progress of one run of one pipeline of one feed.
 *
 * Persisted in key-value storage between chunks, because chunks run in
 * separate requests or processes (queue, batch or Drush).
 */
final class RunState {

  /**
   * Phase: building and writing or pushing items.
   */
  public const PHASE_ITEMS = 'items';

  /**
   * Phase: deleting pushed products that are no longer eligible.
   */
  public const PHASE_SWEEP = 'sweep';

  /**
   * Constructs a run state.
   *
   * @param string $runId
   *   A random run ID.
   * @param string $feedId
   *   The feed ID.
   * @param string $pipeline
   *   One of the FeedRunner::PIPELINE_* constants.
   * @param int $started
   *   When the run started.
   * @param int $total
   *   How many variations matched when the run started (for progress only).
   * @param bool $force
   *   For pushes, resend unchanged items.
   * @param string $phase
   *   The current phase.
   * @param int $lastId
   *   The highest variation ID processed.
   * @param int $processed
   *   Variations processed.
   * @param int $included
   *   Items written to files or eligible for a push.
   * @param int $excluded
   *   Items left out because of errors.
   * @param int $warnings
   *   Warnings recorded.
   * @param int $pushed
   *   Items sent to the Merchant API.
   * @param int $unchanged
   *   Items skipped because their payload hash matched.
   * @param int $failed
   *   Items the Merchant API refused.
   * @param int $deleted
   *   Products deleted from Merchant Center.
   * @param array<string, string> $files
   *   Temporary file URIs being written, keyed by format plugin ID.
   * @param int $updated
   *   When the state was last saved.
   * @param string $cursor
   *   For status pulls, the Merchant API page token of the next page.
   * @param bool $allowMassDelete
   *   For pushes and generations: delete, or publish files that leave out,
   *   more than the feed's deletion limit (confirmed).
   * @param bool $orphansDone
   *   For pushes and purges: products left under old names were retried.
   */
  public function __construct(
    public readonly string $runId,
    public readonly string $feedId,
    public readonly string $pipeline,
    public readonly int $started,
    public int $total = 0,
    public bool $force = FALSE,
    public string $phase = self::PHASE_ITEMS,
    public int $lastId = 0,
    public int $processed = 0,
    public int $included = 0,
    public int $excluded = 0,
    public int $warnings = 0,
    public int $pushed = 0,
    public int $unchanged = 0,
    public int $failed = 0,
    public int $deleted = 0,
    public array $files = [],
    public int $updated = 0,
    public string $cursor = '',
    public bool $allowMassDelete = FALSE,
    public bool $orphansDone = FALSE,
  ) {}

  /**
   * Restores a state from storage.
   *
   * @param array<string, mixed> $values
   *   The stored values.
   */
  public static function fromArray(array $values): self {
    return new self(
      runId: (string) $values['runId'],
      feedId: (string) $values['feedId'],
      pipeline: (string) $values['pipeline'],
      started: (int) $values['started'],
      total: (int) ($values['total'] ?? 0),
      force: (bool) ($values['force'] ?? FALSE),
      phase: (string) ($values['phase'] ?? self::PHASE_ITEMS),
      lastId: (int) ($values['lastId'] ?? 0),
      processed: (int) ($values['processed'] ?? 0),
      included: (int) ($values['included'] ?? 0),
      excluded: (int) ($values['excluded'] ?? 0),
      warnings: (int) ($values['warnings'] ?? 0),
      pushed: (int) ($values['pushed'] ?? 0),
      unchanged: (int) ($values['unchanged'] ?? 0),
      failed: (int) ($values['failed'] ?? 0),
      deleted: (int) ($values['deleted'] ?? 0),
      files: (array) ($values['files'] ?? []),
      updated: (int) ($values['updated'] ?? 0),
      cursor: (string) ($values['cursor'] ?? ''),
      allowMassDelete: (bool) ($values['allowMassDelete'] ?? FALSE),
      orphansDone: (bool) ($values['orphansDone'] ?? FALSE),
    );
  }

  /**
   * Returns the values to store.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function toArray(): array {
    return get_object_vars($this);
  }

}

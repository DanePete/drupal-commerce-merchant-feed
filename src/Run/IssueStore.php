<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores the validation issues of each feed's runs, for the report.
 */
class IssueStore {

  /**
   * The issue table.
   */
  public const TABLE = 'commerce_merchant_feed_issue';

  /**
   * Constructs the store.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(protected Connection $database) {}

  /**
   * Records the issues of a chunk of build results in one insert.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string $run_id
   *   The run ID.
   * @param \Drupal\commerce_merchant_feed\Feed\BuildResult[] $results
   *   The build results.
   */
  public function record(string $feed_id, string $run_id, array $results): void {
    $insert = $this->database->insert(self::TABLE)->fields([
      'feed',
      'run_id',
      'variation_id',
      'product_id',
      'sku',
      'severity',
      'code',
      'attribute',
      'message',
      'arguments',
    ]);
    $rows = 0;
    foreach ($results as $result) {
      foreach ($result->issues as $issue) {
        $insert->values([
          'feed' => $feed_id,
          'run_id' => $run_id,
          'variation_id' => $result->variationId,
          'product_id' => $result->productId,
          'sku' => mb_substr($result->sku, 0, 255),
          'severity' => $issue->severity->value,
          'code' => self::asciiColumn($issue->code),
          'attribute' => self::asciiColumn($issue->attribute),
          'message' => $issue->message->getUntranslatedString(),
          'arguments' => json_encode(array_map('strval', $issue->message->getArguments()), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        ]);
        $rows++;
      }
    }
    if ($rows > 0) {
      $insert->execute();
    }
  }

  /**
   * Fits a code or attribute name into its 64-character ASCII column.
   *
   * Subscribers can add attributes with any name, and MySQL in strict mode
   * and PostgreSQL refuse a row that does not fit, which would stop the run.
   */
  protected static function asciiColumn(string $value): string {
    return substr((string) preg_replace('/[^\x20-\x7E]/u', '?', mb_scrub($value, 'UTF-8')), 0, 64);
  }

  /**
   * Keeps only the issues of the given runs.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string[] $keep_run_ids
   *   The finished run whose report is current, plus any runs in progress.
   */
  public function prune(string $feed_id, array $keep_run_ids): void {
    $delete = $this->database->delete(self::TABLE)->condition('feed', $feed_id);
    if ($keep_run_ids) {
      $delete->condition('run_id', array_values($keep_run_ids), 'NOT IN');
    }
    $delete->execute();
  }

  /**
   * Deletes every issue of a run, or of a feed.
   */
  public function delete(string $feed_id, ?string $run_id = NULL): void {
    $delete = $this->database->delete(self::TABLE)->condition('feed', $feed_id);
    if ($run_id !== NULL) {
      $delete->condition('run_id', $run_id);
    }
    $delete->execute();
  }

  /**
   * Counts a run's issues by severity, and the variations they affect.
   *
   * @return array{error: int, warning: int, error_items: int, warning_items: int}
   *   Issue counts by severity; error_items counts the variations left out,
   *   warning_items those sent with warnings (a left-out variation's
   *   warnings do not count it as sent).
   */
  public function counts(string $feed_id, string $run_id): array {
    $counts = ['error' => 0, 'warning' => 0, 'error_items' => 0, 'warning_items' => 0];
    $query = $this->database->select(self::TABLE, 'i')
      ->condition('i.feed', $feed_id)
      ->condition('i.run_id', $run_id)
      ->groupBy('i.severity');
    $query->addField('i', 'severity');
    $query->addExpression('COUNT(*)', 'issues');
    $query->addExpression('COUNT(DISTINCT i.variation_id)', 'items');
    foreach ($query->execute() as $row) {
      if (isset($counts[$row->severity])) {
        $counts[$row->severity] = (int) $row->issues;
        $counts[$row->severity . '_items'] = (int) $row->items;
      }
    }
    if ($counts['warning'] > 0 && $counts['error'] > 0) {
      // Variations with any issue, less those left out, were sent with
      // warnings only.
      $any = $this->database->select(self::TABLE, 'i')
        ->condition('i.feed', $feed_id)
        ->condition('i.run_id', $run_id);
      $any->addExpression('COUNT(DISTINCT i.variation_id)', 'items');
      $counts['warning_items'] = (int) $any->execute()->fetchField() - $counts['error_items'];
    }
    return $counts;
  }

  /**
   * Counts a run's issues by code, most frequent first.
   *
   * @return array<int, array{severity: string, code: string, attribute: string, count: int}>
   *   The groups.
   */
  public function summary(string $feed_id, string $run_id, int $limit = 20): array {
    $query = $this->database->select(self::TABLE, 'i')
      ->condition('i.feed', $feed_id)
      ->condition('i.run_id', $run_id)
      ->groupBy('i.severity')
      ->groupBy('i.code')
      ->groupBy('i.attribute')
      ->range(0, $limit);
    $query->addField('i', 'severity');
    $query->addField('i', 'code');
    $query->addField('i', 'attribute');
    $query->addExpression('COUNT(*)', 'total');
    $query->orderBy('total', 'DESC');
    $query->orderBy('i.code');
    $groups = [];
    foreach ($query->execute() as $row) {
      $groups[] = [
        'severity' => (string) $row->severity,
        'code' => (string) $row->code,
        'attribute' => (string) $row->attribute,
        'count' => (int) $row->total,
      ];
    }
    return $groups;
  }

  /**
   * Returns a page of a run's issues for the report.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string $run_id
   *   The run ID.
   * @param array{severity?: string, code?: string} $filters
   *   Optional filters.
   * @param int $limit
   *   Rows per page; 0 returns every row (for Drush).
   *
   * @return list<object>
   *   Rows with variation_id, product_id, sku, severity, code, attribute and
   *   a translated "text" property.
   */
  public function page(string $feed_id, string $run_id, array $filters = [], int $limit = 50): array {
    $query = $this->database->select(self::TABLE, 'i')
      ->fields('i', ['variation_id', 'product_id', 'sku', 'severity', 'code', 'attribute', 'message', 'arguments'])
      ->condition('i.feed', $feed_id)
      ->condition('i.run_id', $run_id);
    if (!empty($filters['severity'])) {
      $query->condition('i.severity', $filters['severity']);
    }
    if (!empty($filters['code'])) {
      $query->condition('i.code', $filters['code']);
    }
    $query->orderBy('i.severity')->orderBy('i.variation_id')->orderBy('i.id');
    if ($limit > 0) {
      $query = $query->extend(PagerSelectExtender::class);
      assert($query instanceof PagerSelectExtender);
      $query->limit($limit);
    }
    $rows = [];
    foreach ($query->execute() as $row) {
      $arguments = json_decode((string) $row->arguments, TRUE) ?: [];
      // The message is a literal from this module's code, stored untranslated
      // so the report renders it in the reader's language.
      // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
      $row->text = new TranslatableMarkup((string) $row->message, is_array($arguments) ? $arguments : []);
      unset($row->message, $row->arguments);
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * Returns the issue codes present in a run, for the report filter.
   *
   * @return string[]
   *   The codes.
   */
  public function codes(string $feed_id, string $run_id): array {
    return $this->database->select(self::TABLE, 'i')
      ->fields('i', ['code'])
      ->condition('i.feed', $feed_id)
      ->condition('i.run_id', $run_id)
      ->distinct()
      ->orderBy('i.code')
      ->execute()
      ->fetchCol();
  }

}

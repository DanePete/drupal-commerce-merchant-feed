<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Feed\BuildResult;
use Drupal\commerce_merchant_feed\Feed\IssueSeverity;

/**
 * The rules full pushes and change syncs share: what to send, what to keep.
 */
final class PushPolicy {

  /**
   * Error codes that say the item could not be built this time.
   *
   * They say nothing about the product, so its Merchant Center copy stays:
   * an ERP outage must not delete the catalog.
   */
  public const KEEP_CODES = ['build_failed', 'price_unavailable'];

  /**
   * Refreshes are spread over up to this many days, by variation ID.
   */
  public const SPREAD_DAYS = 7;

  /**
   * Whether a result that is not sent must still leave its product in place.
   */
  public static function keepsProduct(BuildResult $result): bool {
    if ($result->item !== NULL) {
      return FALSE;
    }
    foreach ($result->issues as $issue) {
      if ($issue->severity === IssueSeverity::Error && in_array($issue->code, self::KEEP_CODES, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether Merchant Center already holds this exact payload, recently sent.
   *
   * @param object $row
   *   The sync row.
   * @param string $hash
   *   The new payload hash.
   * @param string $name
   *   The new product input name.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param int $now
   *   The current time.
   */
  public static function isCurrent(object $row, string $hash, string $name, MerchantFeedInterface $feed, int $now): bool {
    return ($row->status ?? '') === SyncStore::SYNCED
      && ($row->hash ?? '') === $hash
      && ($row->name ?? '') === $name
      && ($row->google_status ?? '') !== SyncStore::GOOGLE_MISSING
      && !self::refreshDue((int) ($row->variation_id ?? 0), (int) ($row->changed ?? 0), $feed, $now);
  }

  /**
   * Whether an unchanged product must be sent again before Google expires it.
   *
   * Google expires products not updated for 30 days. Each product is re-sent
   * after the feed's refresh age, less up to a week depending on its ID, so a
   * catalog pushed in one day is refreshed over several days, not all at once.
   */
  public static function refreshDue(int $variation_id, int $sent, MerchantFeedInterface $feed, int $now): bool {
    $days = $feed->getRefreshDays();
    $spread = min(self::SPREAD_DAYS, $days - 1);
    $age = $days - ($spread > 0 ? $variation_id % ($spread + 1) : 0);
    return $now - $sent >= $age * 86400;
  }

}

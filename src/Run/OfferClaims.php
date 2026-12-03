<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Run;

use Drupal\commerce_merchant_feed\Feed\BuildResult;
use Drupal\commerce_merchant_feed\Feed\Issue;
use Drupal\Core\Database\Connection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Gives each item ID of a run to one variation: the lowest that has it.
 *
 * Google trims item IDs and collapses runs of spaces in them, so SKUs that
 * differ only in spacing are one product there. Two variations sending one
 * ID would overwrite each other, and deleting it for one would delete the
 * other's product. Runs walk variation IDs in ascending order, so the first
 * included variation to claim an ID is the lowest, on every run; later ones
 * are left out with duplicate_id. Claims live in a table, one row per item,
 * so memory stays flat however big the catalog.
 */
class OfferClaims {

  /**
   * The claims table.
   */
  public const TABLE = 'commerce_merchant_feed_offer';

  /**
   * Constructs the claims.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(protected Connection $database) {}

  /**
   * Leaves out the variations whose item ID an earlier one of the run has.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string $run_id
   *   The run ID.
   * @param \Drupal\commerce_merchant_feed\Feed\BuildResult[] $results
   *   A chunk's build results.
   *
   * @return \Drupal\commerce_merchant_feed\Feed\BuildResult[]
   *   The results, with later holders of a claimed ID left out.
   */
  public function exclude(string $feed_id, string $run_id, array $results): array {
    $keys = [];
    foreach ($results as $index => $result) {
      if ($result->item !== NULL) {
        $keys[$index] = self::key((string) $result->item->get('id'));
      }
    }
    if (!$keys) {
      return $results;
    }
    $claims = $this->database->select(self::TABLE, 'o')
      ->fields('o', ['offer_key', 'variation_id', 'product_id', 'sku'])
      ->condition('o.feed', $feed_id)
      ->condition('o.run_id', $run_id)
      ->condition('o.offer_key', array_values(array_unique($keys)), 'IN')
      ->execute()
      ->fetchAllAssoc('offer_key');

    // Lowest variation ID first, whatever order the chunk came in.
    $order = array_keys($keys);
    usort($order, static fn (int|string $a, int|string $b): int => $results[$a]->variationId <=> $results[$b]->variationId);

    $insert = $this->database->insert(self::TABLE)->fields([
      'feed',
      'run_id',
      'offer_key',
      'variation_id',
      'product_id',
      'sku',
    ]);
    $new = 0;
    foreach ($order as $index) {
      $result = $results[$index];
      $claim = $claims[$keys[$index]] ?? NULL;
      if ($claim === NULL) {
        $claims[$keys[$index]] = (object) [
          'variation_id' => $result->variationId,
          'product_id' => $result->productId,
          'sku' => $result->sku,
        ];
        $insert->values([
          'feed' => $feed_id,
          'run_id' => $run_id,
          'offer_key' => $keys[$index],
          'variation_id' => $result->variationId,
          'product_id' => $result->productId,
          'sku' => mb_substr($result->sku, 0, 255),
        ]);
        $new++;
        continue;
      }
      if ((int) $claim->variation_id === $result->variationId) {
        // The same chunk again, after Google asked to retry it.
        continue;
      }
      $results[$index] = new BuildResult($result->variationId, $result->productId, $result->sku, NULL, array_merge($result->issues, [
        Issue::error('duplicate_id', 'id', new TranslatableMarkup('Variation @other (SKU "@other_sku", <a href=":url">edit its product</a>) already has the item ID "@id". Google treats both as one product, so only the variation with the lower ID is sent; give each its own SKU.', [
          '@other' => (int) $claim->variation_id,
          '@other_sku' => (string) $claim->sku,
          ':url' => Url::fromRoute('entity.commerce_product.edit_form', ['commerce_product' => (int) $claim->product_id])->toString(),
          '@id' => (string) $result->item?->get('id'),
        ])),
      ]));
    }
    if ($new > 0) {
      $insert->execute();
    }
    return $results;
  }

  /**
   * Forgets the claims of a run, or of every run of a feed.
   */
  public function delete(string $feed_id, ?string $run_id = NULL): void {
    $delete = $this->database->delete(self::TABLE)->condition('feed', $feed_id);
    if ($run_id !== NULL) {
      $delete->condition('run_id', $run_id);
    }
    $delete->execute();
  }

  /**
   * Returns the fixed-length key of an item ID, as Google compares it.
   */
  public static function key(string $offer_id): string {
    return hash('sha256', trim((string) preg_replace('/\s+/u', ' ', $offer_id)));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Hook;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\RetryLaterException;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Hook implementations for Commerce Merchant Feed.
 */
final class MerchantFeedHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FeedRunner $runner,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Only starts runs that are due; the queue worker does the work, a chunk at
   * a time, within cron's time budget for queues.
   */
  #[Hook('cron')]
  public function cron(): void {
    $now = $this->time->getCurrentTime();
    foreach ($this->entityTypeManager->getStorage('commerce_merchant_feed')->loadMultiple() as $feed) {
      if (!$feed instanceof MerchantFeedInterface || !$feed->status() || $feed->getInterval() === MerchantFeedInterface::INTERVAL_MANUAL) {
        continue;
      }
      if ($feed->getFormats()) {
        $this->schedule($feed, FeedRunner::PIPELINE_GENERATE, $now);
      }
      if ($feed->isMerchantApiEnabled()) {
        $this->schedule($feed, FeedRunner::PIPELINE_PUSH, $now);
        $this->schedule($feed, FeedRunner::PIPELINE_STATUS, $now);
      }
    }
  }

  /**
   * Starts a pipeline when its interval has passed and nothing is running.
   */
  protected function schedule(MerchantFeedInterface $feed, string $pipeline, int $now): void {
    $feed_id = (string) $feed->id();
    if ($this->runner->isRunning($feed_id, $pipeline)) {
      return;
    }
    $last = (int) ($this->runner->getSummary($feed_id, $pipeline)['finished'] ?? 0);
    if ($now - $last < $feed->getInterval()) {
      return;
    }
    try {
      $this->runner->enqueue($feed, $pipeline);
    }
    catch (FeedConfigurationException $e) {
      $this->runner->recordFailure($feed_id, $pipeline, $e->getMessage());
    }
    catch (RetryLaterException) {
      // Another process holds the feed; the next cron run tries again.
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for commerce_merchant_feed.
   *
   * Products already pushed to Merchant Center stay there: deleting them is
   * a deliberate act (the Purge operation or Drush), not a side effect.
   */
  #[Hook('commerce_merchant_feed_delete')]
  public function feedDelete(MerchantFeedInterface $feed): void {
    $this->runner->deleteFeedData((string) $feed->id(), $feed->getFileDirectory());
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'entity.commerce_merchant_feed.collection') {
      return '<p>' . $this->t("Each feed publishes one store, language and country to Google Merchant Center and ChatGPT, as files and optionally through the Merchant API. Prices are always the anonymous visitor's price.") . '</p>';
    }
    if ($route_name !== 'help.page.commerce_merchant_feed') {
      return NULL;
    }
    $collection = Url::fromRoute('entity.commerce_merchant_feed.collection')->toString();
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Commerce Merchant Feed publishes your Drupal Commerce catalog to Google Merchant Center and to ChatGPT shopping. Each feed covers one store, one content language and one target country.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Feed files') . '</dt>';
    $output .= '<dd>' . $this->t('Feeds are written as Google XML (RSS 2.0), Google TSV and OpenAI JSONL, in batches by cron or Drush, and served at a stable URL that Merchant Center or OpenAI fetches on a schedule. A file is replaced only when a run completes.') . '</dd>';
    $output .= '<dt>' . $this->t('Merchant API') . '</dt>';
    $output .= '<dd>' . $this->t('Products can also be pushed to a Merchant API data source with a Google service account key kept in the Key module. Changed products are sent, unchanged ones again before Google expires them after 30 days, and products that are unpublished, deleted or no longer in the feed are deleted from Merchant Center, up to a deletion limit per run that stops a configuration slip from emptying it. Saved products and Commerce Stock transactions are pushed on the next cron run instead of waiting for the schedule.') . '</dd>';
    $output .= '<dt>' . $this->t('Price guard') . '</dt>';
    $output .= '<dd>' . $this->t('Prices are resolved through Commerce price resolvers for an anonymous customer, as the anonymous user, in a request with an empty session, so prices that depend on the logged-in user, the session or a cookie stay out of the feed. Resolvers that cache prices only by product, from earlier in the same process, are beyond this: key such caches by customer. The optional probe warns about resolvers that read the current user.') . '</dd>';
    $output .= '<dt>' . $this->t('Merchant Center status') . '</dt>';
    $output .= '<dd>' . $this->t("With the Merchant API on, the module also reads Google's verdict on every pushed product (approved, limited, disapproved or pending) and Google's issues, and shows them in the report.") . '</dd>';
    $output .= '<dt>' . $this->t('Validation report') . '</dt>';
    $output .= '<dd>' . $this->t("Each run records which products were left out, or sent with a shortened or missing value, and why. Open a feed's Report tab, or run <code>drush commerce-merchant-feed:validate</code>.") . '</dd>';
    $output .= '</dl>';
    $output .= '<p>' . $this->t('Manage feeds on the <a href=":url">Merchant feeds</a> page.', [':url' => $collection]) . '</p>';
    return $output;
  }

}

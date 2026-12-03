<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\MerchantApi\ApiException;
use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\IssueStore;
use Drupal\commerce_merchant_feed\Run\RetryLaterException;
use Drupal\commerce_merchant_feed\Run\RunState;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for merchant feeds, for operators and deploy scripts.
 */
final class MerchantFeedCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * How long a push waits in total for Google to accept more requests.
   */
  private const MAX_WAIT = 900;

  /**
   * Constructs the commands.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner.
   * @param \Drupal\commerce_merchant_feed\Run\IssueStore $issueStore
   *   The issue store.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient $apiClient
   *   The Merchant API client.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader $credentialsLoader
   *   The credentials loader.
   * @param \Drupal\commerce_merchant_feed\Run\SyncStore $syncStore
   *   The sync store.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'commerce_merchant_feed.runner')]
    protected FeedRunner $runner,
    #[Autowire(service: 'commerce_merchant_feed.issue_store')]
    protected IssueStore $issueStore,
    #[Autowire(service: 'commerce_merchant_feed.api_client')]
    protected MerchantApiClient $apiClient,
    #[Autowire(service: 'commerce_merchant_feed.credentials_loader')]
    protected CredentialsLoader $credentialsLoader,
    #[Autowire(service: 'commerce_merchant_feed.sync_store')]
    protected SyncStore $syncStore,
  ) {
    parent::__construct();
  }

  /**
   * Lists merchant feeds and their latest runs.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:list', aliases: ['cmf-list'])]
  #[CLI\FieldLabels(labels: [
    'id' => 'ID',
    'label' => 'Label',
    'status' => 'Status',
    'formats' => 'Formats',
    'api' => 'Merchant API',
    'generated' => 'Last generated',
    'pushed' => 'Last pushed',
  ])]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:list', description: 'Show every feed.')]
  public function listFeeds(array $options = ['format' => 'table']): RowsOfFields {
    $rows = [];
    foreach ($this->entityTypeManager->getStorage('commerce_merchant_feed')->loadMultiple() as $feed) {
      if (!$feed instanceof MerchantFeedInterface) {
        continue;
      }
      $rows[$feed->id()] = [
        'id' => $feed->id(),
        'label' => $feed->label(),
        'status' => $feed->status() ? 'enabled' : 'disabled',
        'formats' => implode(', ', $feed->getFormats()),
        'api' => $feed->isMerchantApiEnabled() ? 'on' : 'off',
        'generated' => $this->describe((string) $feed->id(), FeedRunner::PIPELINE_GENERATE),
        'pushed' => $this->describe((string) $feed->id(), FeedRunner::PIPELINE_PUSH),
      ];
    }
    return new RowsOfFields($rows);
  }

  /**
   * Generates feed files now, in this process.
   *
   * @param string $feed_id
   *   The feed ID, or omit it with --all.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:generate', aliases: ['cmf-generate'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  #[CLI\Option(name: 'all', description: 'Generate every enabled feed that has file formats.')]
  #[CLI\Option(name: 'allow-mass-delete', description: "Publish files that leave out more products than the feed's deletion limit. Use only after checking why so many products left the feed.")]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:generate acme_us', description: 'Rebuild the acme_us files.')]
  public function generate(string $feed_id = '', array $options = ['all' => FALSE, 'allow-mass-delete' => FALSE]): int {
    $status = self::EXIT_SUCCESS;
    foreach ($this->feeds($feed_id, (bool) $options['all'], static fn (MerchantFeedInterface $feed): bool => $feed->getFormats() !== []) as $feed) {
      $status = max($status, $this->run($feed, FeedRunner::PIPELINE_GENERATE, FALSE, (bool) $options['allow-mass-delete']));
    }
    return $status;
  }

  /**
   * Builds and checks every item without writing or sending anything.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:validate', aliases: ['cmf-validate'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  #[CLI\Option(name: 'limit', description: 'How many issues to list (0 for all).')]
  #[CLI\Option(name: 'fail-on', description: 'Exit non-zero on "error" (items left out), "warning" (any issue) or "none".')]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:validate acme_us --fail-on=error', description: 'Fail a deploy check when products would be left out.')]
  public function validate(string $feed_id, array $options = ['limit' => 20, 'fail-on' => 'error']): int {
    $feed = $this->feeds($feed_id, FALSE)[0];
    $status = $this->run($feed, FeedRunner::PIPELINE_VALIDATE);
    if ($status !== self::EXIT_SUCCESS) {
      return $status;
    }
    $run_id = $this->runner->getReportRunId((string) $feed->id());
    if ($run_id === NULL) {
      return self::EXIT_FAILURE;
    }
    $counts = $this->issueStore->counts((string) $feed->id(), $run_id);
    $limit = (int) $options['limit'];
    $rows = [];
    foreach ($this->issueStore->page((string) $feed->id(), $run_id, [], 0) as $row) {
      if ($limit > 0 && count($rows) >= $limit) {
        break;
      }
      $rows[] = [$row->severity, $row->sku, $row->code, $row->attribute, (string) $row->text];
    }
    if ($rows) {
      $this->io()->table(['Severity', 'SKU', 'Code', 'Attribute', 'Problem'], $rows);
    }
    $this->io()->writeln(dt('Left out: @errors. Sent with warnings: @warnings.', [
      '@errors' => $counts['error_items'],
      '@warnings' => $counts['warning_items'],
    ]));
    return match ((string) $options['fail-on']) {
      'none' => self::EXIT_SUCCESS,
      'warning' => $counts['error'] + $counts['warning'] > 0 ? self::EXIT_FAILURE : self::EXIT_SUCCESS,
      default => $counts['error'] > 0 ? self::EXIT_FAILURE : self::EXIT_SUCCESS,
    };
  }

  /**
   * Pushes new and changed products to the Merchant API now.
   *
   * @param string $feed_id
   *   The feed ID, or omit it with --all.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:push', aliases: ['cmf-push'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  #[CLI\Option(name: 'all', description: 'Push every enabled feed that uses the Merchant API.')]
  #[CLI\Option(name: 'force', description: 'Resend products whose data has not changed.')]
  #[CLI\Option(name: 'allow-mass-delete', description: "Delete beyond the feed's deletion limit. Use only after checking why so many products left the feed.")]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:push acme_us', description: 'Send changes and delete products that left the feed.')]
  public function push(
    string $feed_id = '',
    array $options = ['all' => FALSE, 'force' => FALSE, 'allow-mass-delete' => FALSE],
  ): int {
    $status = self::EXIT_SUCCESS;
    foreach ($this->feeds($feed_id, (bool) $options['all'], static fn (MerchantFeedInterface $feed): bool => $feed->isMerchantApiEnabled()) as $feed) {
      $status = max($status, $this->run($feed, FeedRunner::PIPELINE_PUSH, (bool) $options['force'], (bool) $options['allow-mass-delete']));
    }
    return $status;
  }

  /**
   * Reads Merchant Center's verdict on every pushed product.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:google-status', aliases: ['cmf-status'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  #[CLI\Option(name: 'limit', description: 'How many disapproved or limited products to list.')]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:google-status acme_us', description: 'Show what Google disapproved, and why.')]
  public function googleStatus(string $feed_id, array $options = ['limit' => 20]): int {
    $feed = $this->feeds($feed_id, FALSE)[0];
    $status = $this->run($feed, FeedRunner::PIPELINE_STATUS);
    if ($status !== self::EXIT_SUCCESS) {
      return $status;
    }
    $counts = $this->syncStore->googleCounts((string) $feed->id());
    $this->io()->writeln(dt('Approved: @approved. Limited: @limited. Disapproved: @disapproved. Pending: @pending. No longer listed: @missing.', [
      '@approved' => $counts[SyncStore::GOOGLE_APPROVED] ?? 0,
      '@limited' => $counts[SyncStore::GOOGLE_LIMITED] ?? 0,
      '@disapproved' => $counts[SyncStore::GOOGLE_DISAPPROVED] ?? 0,
      '@pending' => $counts[SyncStore::GOOGLE_PENDING] ?? 0,
      '@missing' => $counts[SyncStore::GOOGLE_MISSING] ?? 0,
    ]));
    $rows = [];
    foreach ($this->syncStore->googleProblems((string) $feed->id(), max(1, (int) $options['limit'])) as $problem) {
      foreach ($problem->issues as $issue) {
        $rows[] = [$problem->variation_id, $problem->google_status, $issue['attribute'], $issue['description']];
      }
    }
    if ($rows) {
      $this->io()->table(['Variation', 'Status', 'Attribute', 'Issue'], $rows);
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Deletes every product a feed pushed from Merchant Center.
   *
   * @param string $feed_id
   *   The feed ID.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:purge', aliases: ['cmf-purge'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:purge acme_us', description: 'Remove the feed from Merchant Center, for example before deleting it.')]
  public function purge(string $feed_id): int {
    $feed = $this->feeds($feed_id, FALSE)[0];
    if (!$this->io()->confirm(dt('Delete every product the @feed feed pushed from Merchant Center?', ['@feed' => $feed->label()]), FALSE)) {
      return self::EXIT_FAILURE;
    }
    return $this->run($feed, FeedRunner::PIPELINE_PURGE);
  }

  /**
   * Checks the Merchant API settings by reading the feed's data source.
   *
   * @param string $feed_id
   *   The feed ID.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:check-connection', aliases: ['cmf-check'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  public function checkConnection(string $feed_id): int {
    $feed = $this->feeds($feed_id, FALSE)[0];
    try {
      $data_source = $this->apiClient->getDataSource($this->credentialsLoader->load($feed->getCredentialsKeyId()), $feed->getDataSourceName());
    }
    catch (FeedConfigurationException | ApiException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->io()->writeln(dt('Connected to @name (input: @input).', [
      '@name' => (string) ($data_source['displayName'] ?? $feed->getDataSourceName()),
      '@input' => (string) ($data_source['input'] ?? 'unknown'),
    ]));
    if (($data_source['input'] ?? 'API') !== 'API') {
      $this->logger()->error(dt('The data source does not take API input.'));
      return self::EXIT_FAILURE;
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Registers the key's Google Cloud project with the Merchant Center account.
   *
   * @param string $feed_id
   *   The feed ID.
   * @param string $developer_email
   *   A person's address for Google's API notices.
   */
  #[CLI\Command(name: 'commerce-merchant-feed:register-gcp', aliases: ['cmf-register'])]
  #[CLI\Argument(name: 'feed_id', description: 'The feed machine name.')]
  #[CLI\Argument(name: 'developer_email', description: 'A person\'s email address for API notices; not the service account.')]
  #[CLI\Usage(name: 'drush commerce-merchant-feed:register-gcp acme_us dev@example.test', description: 'One-time setup Google requires before any other call.')]
  public function registerGcp(string $feed_id, string $developer_email): int {
    $feed = $this->feeds($feed_id, FALSE)[0];
    if (!filter_var($developer_email, FILTER_VALIDATE_EMAIL)) {
      $this->logger()->error(dt('That is not an email address.'));
      return self::EXIT_FAILURE;
    }
    try {
      $this->apiClient->registerGcp($this->credentialsLoader->load($feed->getCredentialsKeyId()), $feed->getMerchantAccountId(), $developer_email);
    }
    catch (FeedConfigurationException | ApiException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->io()->success(dt('The Google Cloud project is registered with account @account.', ['@account' => $feed->getMerchantAccountId()]));
    return self::EXIT_SUCCESS;
  }

  /**
   * Runs a pipeline in this process, showing progress.
   */
  private function run(MerchantFeedInterface $feed, string $pipeline, bool $force = FALSE, bool $allow_mass_delete = FALSE): int {
    $waited = 0;
    $progress = function (RunState $state): void {
      $this->logger()->info(dt('@feed: @processed of about @total variations (@phase).', [
        '@feed' => $state->feedId,
        '@processed' => $state->processed,
        '@total' => $state->total,
        '@phase' => $state->phase,
      ]));
    };
    $wait = function (RetryLaterException $e) use (&$waited): bool {
      if ($waited + $e->delay > self::MAX_WAIT) {
        return FALSE;
      }
      $this->logger()->notice(dt('@reason Waiting @delay seconds.', [
        '@reason' => $e->getMessage(),
        '@delay' => $e->delay,
      ]));
      sleep($e->delay);
      $waited += $e->delay;
      return TRUE;
    };
    try {
      $summary = $this->runner->runNow($feed, $pipeline, $force, $progress, $wait, $allow_mass_delete);
    }
    catch (FeedConfigurationException | RetryLaterException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if (!empty($summary['queued'])) {
      $this->logger()->warning(dt('@feed: Google is still throttling; the run continues in the queue on the next cron runs.', ['@feed' => $feed->id()]));
      return self::EXIT_FAILURE;
    }
    if (empty($summary['success'])) {
      $this->logger()->error(dt('@feed: @pipeline failed: @error', [
        '@feed' => $feed->id(),
        '@pipeline' => $pipeline,
        '@error' => (string) ($summary['error'] ?? ''),
      ]));
      return self::EXIT_FAILURE;
    }
    $this->io()->success(dt('@feed: @pipeline done. @included included, @excluded left out, @warnings warnings, @pushed sent, @unchanged unchanged, @deleted deleted, @failed refused.', [
      '@feed' => $feed->id(),
      '@pipeline' => $pipeline,
      '@included' => $summary['included'],
      '@excluded' => $summary['excluded'],
      '@warnings' => $summary['warnings'],
      '@pushed' => $summary['pushed'],
      '@unchanged' => $summary['unchanged'],
      '@deleted' => $summary['deleted'],
      '@failed' => $summary['failed'],
    ]));
    return (int) $summary['failed'] > 0 ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Loads the feeds a command acts on.
   *
   * @param string $feed_id
   *   One feed ID, or ''.
   * @param bool $all
   *   Every enabled feed matching $filter.
   * @param callable|null $filter
   *   Narrows --all.
   *
   * @return list<\Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface>
   *   The feeds.
   *
   * @throws \InvalidArgumentException
   *   When the feed does not exist or no feed was named.
   */
  private function feeds(string $feed_id, bool $all, ?callable $filter = NULL): array {
    $storage = $this->entityTypeManager->getStorage('commerce_merchant_feed');
    if ($all) {
      $feeds = array_filter($storage->loadMultiple(), static fn ($feed): bool => $feed instanceof MerchantFeedInterface && $feed->status() && ($filter === NULL || $filter($feed)));
      return array_values($feeds);
    }
    if ($feed_id === '') {
      throw new \InvalidArgumentException(dt('Name a feed, or use --all.'));
    }
    $feed = $storage->load($feed_id);
    if (!$feed instanceof MerchantFeedInterface) {
      throw new \InvalidArgumentException(dt('There is no merchant feed "@id".', ['@id' => $feed_id]));
    }
    return [$feed];
  }

  /**
   * Describes a pipeline's latest run.
   */
  private function describe(string $feed_id, string $pipeline): string {
    $state = $this->runner->getState($feed_id, $pipeline);
    if ($state !== NULL) {
      return dt('running (@processed/@total)', ['@processed' => $state->processed, '@total' => $state->total]);
    }
    $summary = $this->runner->getSummary($feed_id, $pipeline);
    if ($summary === NULL) {
      return dt('never');
    }
    return date('Y-m-d H:i', (int) $summary['finished']) . (empty($summary['success']) ? ' ' . dt('failed') : '');
  }

}

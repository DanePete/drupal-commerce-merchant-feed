<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Controller;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\IssueStore;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\commerce_merchant_feed\Ui\ScrollableTable;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows which products a feed left out or degraded, and why.
 */
final class FeedReportController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * Issues per page.
   */
  public const PER_PAGE = 50;

  /**
   * Constructs the controller.
   *
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner.
   * @param \Drupal\commerce_merchant_feed\Run\IssueStore $issueStore
   *   The issue store.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\commerce_merchant_feed\Run\SyncStore $syncStore
   *   The sync store.
   */
  public function __construct(
    protected FeedRunner $runner,
    protected IssueStore $issueStore,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
    protected SyncStore $syncStore,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('commerce_merchant_feed.runner'),
      $container->get('commerce_merchant_feed.issue_store'),
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
      $container->get('commerce_merchant_feed.sync_store'),
    );
  }

  /**
   * Returns the page title.
   */
  public function title(MerchantFeedInterface $commerce_merchant_feed): TranslatableMarkup {
    return $this->t('Report: @label', ['@label' => $commerce_merchant_feed->label()]);
  }

  /**
   * Builds the report.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function report(MerchantFeedInterface $commerce_merchant_feed, Request $request): array {
    $feed_id = (string) $commerce_merchant_feed->id();
    $cacheability = (new CacheableMetadata())
      ->addCacheableDependency($commerce_merchant_feed)
      ->addCacheTags([FeedRunner::statusCacheTag($feed_id)])
      ->addCacheContexts(['url.query_args:severity', 'url.query_args:code', 'url.query_args:page', 'user.permissions']);

    $build = [];
    $build['runs'] = $this->runsTable($commerce_merchant_feed);
    if ($commerce_merchant_feed->isMerchantApiEnabled()) {
      $build['google'] = $this->googleStatus($commerce_merchant_feed, $cacheability);
    }

    $run_id = $this->runner->getReportRunId($feed_id);
    if ($run_id === NULL) {
      $build['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('No run has completed yet. Generate or validate the feed to see which products it includes.'),
      ];
      $cacheability->applyTo($build);
      return $build;
    }

    $severity = (string) $request->query->get('severity', '');
    $severity = in_array($severity, ['error', 'warning'], TRUE) ? $severity : '';
    $codes = $this->issueStore->codes($feed_id, $run_id);
    $code = (string) $request->query->get('code', '');
    $code = in_array($code, $codes, TRUE) ? $code : '';

    $counts = $this->issueStore->counts($feed_id, $run_id);
    $build['summary'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Latest completed run'),
      '#items' => [
        $this->formatPlural($counts['error_items'], '1 product left out of the feed.', '@count products left out of the feed.'),
        $this->formatPlural($counts['warning_items'], '1 product sent with warnings.', '@count products sent with warnings.'),
      ],
    ];
    $build['common'] = $this->commonIssues($commerce_merchant_feed, $run_id);
    $build['filters'] = $this->filters($commerce_merchant_feed, $severity, $code);

    $rows = $this->issueStore->page($feed_id, $run_id, array_filter(['severity' => $severity, 'code' => $code]), self::PER_PAGE);
    $product_ids = array_unique(array_filter(array_map(static fn (object $row): int => (int) $row->product_id, $rows)));
    $products = $product_ids ? $this->entityTypeManager->getStorage('commerce_product')->loadMultiple($product_ids) : [];
    $table_rows = [];
    foreach ($rows as $row) {
      $product = $products[$row->product_id] ?? NULL;
      $product_cell = ['#plain_text' => (string) $this->t('Product @id (deleted)', ['@id' => $row->product_id])];
      if ($product !== NULL) {
        $product_cell = $this->productCell($product, $cacheability);
      }
      $table_rows[] = [
        'severity' => $row->severity === 'error' ? $this->t('Left out') : $this->t('Warning'),
        'sku' => ['data' => ['#plain_text' => (string) $row->sku]],
        'product' => ['data' => $product_cell],
        'attribute' => ['data' => ['#plain_text' => (string) $row->attribute]],
        'problem' => ['data' => ['#markup' => $row->text]],
      ];
    }
    $build['issues'] = ScrollableTable::wrap([
      '#type' => 'table',
      '#caption' => $this->t('Issues'),
      '#header' => [
        $this->t('Outcome'),
        $this->t('SKU'),
        $this->t('Product'),
        $this->t('Attribute'),
        $this->t('Problem'),
      ],
      '#rows' => $table_rows,
      '#empty' => $this->t('No issues match.'),
      '#attributes' => ['class' => ['commerce-merchant-feed-issues']],
    ], $this->t('Issues'));
    $build['pager'] = ['#type' => 'pager'];
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Builds the table of each pipeline's latest run.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function runsTable(MerchantFeedInterface $feed): array {
    $labels = [
      FeedRunner::PIPELINE_GENERATE => $this->t('Generate files'),
      FeedRunner::PIPELINE_VALIDATE => $this->t('Validate'),
      FeedRunner::PIPELINE_PUSH => $this->t('Merchant API push'),
      FeedRunner::PIPELINE_PURGE => $this->t('Delete from Merchant Center'),
      FeedRunner::PIPELINE_STATUS => $this->t('Read Google status'),
    ];
    $rows = [];
    foreach ($labels as $pipeline => $label) {
      $state = $this->runner->getState((string) $feed->id(), $pipeline);
      $summary = $this->runner->getSummary((string) $feed->id(), $pipeline);
      if ($state === NULL && $summary === NULL) {
        continue;
      }
      if ($state !== NULL) {
        $outcome = $this->t('In progress: @processed of about @total variations', [
          '@processed' => $state->processed,
          '@total' => $state->total,
        ]);
        $when = $this->dateFormatter->format($state->started, 'short');
      }
      else {
        $outcome = !empty($summary['success']) ? $this->outcome($pipeline, $summary) : $this->t('Failed: @error', ['@error' => (string) $summary['error']]);
        $when = $this->dateFormatter->format((int) $summary['finished'], 'short');
      }
      $rows[] = [$label, $when, $outcome];
    }
    return ScrollableTable::wrap([
      '#type' => 'table',
      '#caption' => $this->t('Latest runs'),
      '#header' => [$this->t('Run'), $this->t('Time'), $this->t('Outcome')],
      '#rows' => $rows,
      '#empty' => $this->t('Nothing has run yet.'),
    ], $this->t('Latest runs'));
  }

  /**
   * Describes a successful run with the counts that matter for its pipeline.
   *
   * @param string $pipeline
   *   The pipeline.
   * @param array<string, mixed> $summary
   *   The run summary.
   */
  protected function outcome(string $pipeline, array $summary): TranslatableMarkup {
    return match ($pipeline) {
      FeedRunner::PIPELINE_PUSH => $this->t('Completed: @pushed sent, @unchanged unchanged, @deleted deleted, @failed refused, @excluded left out', [
        '@pushed' => $summary['pushed'],
        '@unchanged' => $summary['unchanged'],
        '@deleted' => $summary['deleted'],
        '@failed' => $summary['failed'],
        '@excluded' => $summary['excluded'],
      ]),
      FeedRunner::PIPELINE_PURGE => $this->t('Completed: @deleted deleted', ['@deleted' => $summary['deleted']]),
      FeedRunner::PIPELINE_STATUS => $this->t('Completed: @matched matched, @disapproved disapproved, @limited limited, @missing no longer listed', [
        '@matched' => $summary['included'],
        '@disapproved' => $summary['failed'],
        '@limited' => $summary['warnings'],
        '@missing' => $summary['excluded'],
      ]),
      default => $this->t('Completed: @included included, @excluded left out, @warnings warnings', [
        '@included' => $summary['included'],
        '@excluded' => $summary['excluded'],
        '@warnings' => $summary['warnings'],
      ]),
    };
  }

  /**
   * Shows Merchant Center's verdict on the pushed products.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function googleStatus(MerchantFeedInterface $feed, CacheableMetadata $cacheability): array {
    $feed_id = (string) $feed->id();
    $counts = $this->syncStore->googleCounts($feed_id) + [
      SyncStore::GOOGLE_APPROVED => 0,
      SyncStore::GOOGLE_LIMITED => 0,
      SyncStore::GOOGLE_DISAPPROVED => 0,
      SyncStore::GOOGLE_PENDING => 0,
      '' => 0,
    ];
    $build = [
      '#type' => 'details',
      '#title' => $this->t('Merchant Center status'),
      '#open' => TRUE,
    ];
    $build['counts'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Approved: @count', ['@count' => $counts[SyncStore::GOOGLE_APPROVED]]),
        $this->t('Limited (demoted): @count', ['@count' => $counts[SyncStore::GOOGLE_LIMITED]]),
        $this->t('Disapproved: @count', ['@count' => $counts[SyncStore::GOOGLE_DISAPPROVED]]),
        $this->t('Pending review: @count', ['@count' => $counts[SyncStore::GOOGLE_PENDING]]),
        $this->t('Not checked yet: @count', ['@count' => $counts['']]),
      ],
    ];
    $problems = $this->syncStore->googleProblems($feed_id, self::PER_PAGE);
    $variations = $problems ? $this->entityTypeManager->getStorage('commerce_product_variation')->loadMultiple(array_map(static fn (object $row): int => (int) $row->variation_id, $problems)) : [];
    $rows = [];
    foreach ($problems as $problem) {
      $variation = $variations[$problem->variation_id] ?? NULL;
      $product_cell = ['#plain_text' => (string) $this->t('Variation @id (deleted)', ['@id' => $problem->variation_id])];
      $sku = '';
      if ($variation instanceof ProductVariationInterface) {
        $cacheability->addCacheableDependency($variation);
        $sku = (string) $variation->getSku();
        $product = $variation->getProduct();
        if ($product) {
          $product_cell = $this->productCell($product, $cacheability);
        }
      }
      $issues = [];
      foreach ($problem->issues as $issue) {
        $issues[] = ['#plain_text' => trim(($issue['attribute'] ? $issue['attribute'] . ': ' : '') . $issue['description'] . ($issue['countries'] ? ' (' . $issue['countries'] . ')' : ''))];
      }
      $rows[] = [
        'status' => $problem->google_status === SyncStore::GOOGLE_DISAPPROVED ? $this->t('Disapproved') : $this->t('Limited'),
        'sku' => ['data' => ['#plain_text' => $sku]],
        'product' => ['data' => $product_cell],
        'issues' => ['data' => ['#theme' => 'item_list', '#items' => $issues]],
      ];
    }
    $build['problems'] = ScrollableTable::wrap([
      '#type' => 'table',
      '#caption' => $this->t('Products Google disapproved or limited'),
      '#header' => [$this->t('Status'), $this->t('SKU'), $this->t('Product'), $this->t("Google's issues")],
      '#rows' => $rows,
      '#empty' => $this->t('Google reports no disapproved or limited products.'),
    ], $this->t('Products Google disapproved or limited'));
    return $build;
  }

  /**
   * Links a product to its edit form when the reader may edit it.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function productCell(EntityInterface $product, CacheableMetadata $cacheability): array {
    $access = $product->access('update', NULL, TRUE);
    $cacheability->addCacheableDependency($product)->addCacheableDependency($access);
    if (!$access->isAllowed()) {
      return ['#plain_text' => (string) $product->label()];
    }
    return [
      '#type' => 'link',
      '#title' => $product->label(),
      '#url' => $product->toUrl('edit-form'),
    ];
  }

  /**
   * Lists the most frequent issues.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function commonIssues(MerchantFeedInterface $feed, string $run_id): array {
    $items = [];
    foreach ($this->issueStore->summary((string) $feed->id(), $run_id, 10) as $group) {
      $items[] = [
        '#type' => 'link',
        '#title' => $this->t('@count × @code (@attribute, @severity)', [
          '@count' => $group['count'],
          '@code' => $group['code'],
          '@attribute' => $group['attribute'] !== '' ? $group['attribute'] : $this->t('whole item'),
          '@severity' => $group['severity'] === 'error' ? $this->t('left out') : $this->t('warning'),
        ]),
        '#url' => Url::fromRoute('commerce_merchant_feed.report', ['commerce_merchant_feed' => $feed->id()], ['query' => ['code' => $group['code']]]),
      ];
    }
    return [
      '#theme' => 'item_list',
      '#title' => $this->t('Most frequent issues'),
      '#items' => $items,
      '#access' => $items !== [],
    ];
  }

  /**
   * Builds filter links; links need no JavaScript and work by keyboard.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  protected function filters(MerchantFeedInterface $feed, string $severity, string $code): array {
    $route = 'commerce_merchant_feed.report';
    $parameters = ['commerce_merchant_feed' => $feed->id()];
    $items = [];
    foreach (['' => $this->t('All'), 'error' => $this->t('Left out'), 'warning' => $this->t('Warnings')] as $value => $title) {
      // The current choice is plain bold text, so it is told apart by more
      // than color, and announced as current.
      $items[] = $value === $severity
        ? [
          '#type' => 'html_tag',
          '#tag' => 'strong',
          '#value' => $title,
          '#attributes' => ['aria-current' => 'true'],
        ]
        : [
          '#type' => 'link',
          '#title' => $title,
          '#url' => Url::fromRoute($route, $parameters, ['query' => array_filter(['severity' => $value, 'code' => $code])]),
        ];
    }
    $build = [
      '#type' => 'container',
      'severity' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Show issues'),
        '#items' => $items,
        '#attributes' => ['class' => ['inline', 'commerce-merchant-feed-filters']],
      ],
      '#attached' => ['library' => ['commerce_merchant_feed/admin']],
    ];
    if ($code !== '') {
      $build['code'] = [
        '#type' => 'link',
        '#title' => $this->t('Clear the "@code" filter', ['@code' => $code]),
        '#url' => Url::fromRoute($route, $parameters, ['query' => array_filter(['severity' => $severity])]),
      ];
    }
    return $build;
  }

}

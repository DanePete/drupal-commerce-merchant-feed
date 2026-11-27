<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Ui\ScrollableTable;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists merchant feeds with their latest run and their file URLs.
 */
class MerchantFeedListBuilder extends ConfigEntityListBuilder {

  /**
   * Constructs the list builder.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The storage.
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner.
   * @param \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager $formatManager
   *   The format plugin manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected FeedRunner $runner,
    protected FeedFormatManager $formatManager,
    protected DateFormatterInterface $dateFormatter,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('commerce_merchant_feed.runner'),
      $container->get('plugin.manager.commerce_merchant_feed.format'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header cells.
   */
  public function buildHeader() {
    return [
      'label' => $this->t('Feed'),
      'files' => $this->t('Files'),
      'generated' => $this->t('Last generated'),
      'pushed' => $this->t('Last pushed'),
      'status' => $this->t('Status'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The row cells.
   */
  public function buildRow(EntityInterface $entity) {
    assert($entity instanceof MerchantFeedInterface);
    $feed_id = (string) $entity->id();
    $files = [];
    foreach ($entity->getFormats() as $format_id) {
      if ($this->formatManager->hasDefinition($format_id)) {
        $filename = $this->formatManager->getDefinition($format_id)['filename'];
        $files[] = [
          '#type' => 'link',
          '#title' => $filename,
          '#url' => Url::fromRoute('commerce_merchant_feed.feed_file', [
            'commerce_merchant_feed' => $feed_id,
            'filename' => $filename,
          ]),
        ];
      }
    }
    $row = [
      'label' => $entity->label(),
      'files' => [
        'data' => $files ? [
          '#theme' => 'item_list',
          '#items' => $files,
          '#attributes' => ['class' => ['commerce-merchant-feed-files']],
          '#attached' => ['library' => ['commerce_merchant_feed/admin']],
        ] : ['#markup' => $this->t('None')],
      ],
      'generated' => $entity->getFormats() ? $this->describeRun($feed_id, FeedRunner::PIPELINE_GENERATE) : $this->t('No files'),
      'pushed' => $entity->isMerchantApiEnabled() ? $this->describeRun($feed_id, FeedRunner::PIPELINE_PUSH) : $this->t('Merchant API off'),
      'status' => $entity->status() ? $this->t('Enabled') : $this->t('Disabled'),
    ];
    return $row + parent::buildRow($entity);
  }

  /**
   * Describes a pipeline's latest run in words, never only by color.
   */
  protected function describeRun(string $feed_id, string $pipeline): string {
    $state = $this->runner->getState($feed_id, $pipeline);
    if ($state !== NULL) {
      return (string) $this->t('Running: @processed of @total variations', [
        '@processed' => $state->processed,
        '@total' => $state->total,
      ]);
    }
    $summary = $this->runner->getSummary($feed_id, $pipeline);
    if ($summary === NULL) {
      return (string) $this->t('Never');
    }
    $date = $this->dateFormatter->format((int) $summary['finished'], 'short');
    if (empty($summary['success'])) {
      return (string) $this->t('Failed @date', ['@date' => $date]);
    }
    if ($pipeline === FeedRunner::PIPELINE_PUSH) {
      return (string) $this->t('@date: @pushed sent, @unchanged unchanged, @deleted deleted, @failed refused', [
        '@date' => $date,
        '@pushed' => $summary['pushed'],
        '@unchanged' => $summary['unchanged'],
        '@deleted' => $summary['deleted'],
        '@failed' => $summary['failed'],
      ]);
    }
    return (string) $this->t('@date: @included included, @excluded left out', [
      '@date' => $date,
      '@included' => $summary['included'],
      '@excluded' => $summary['excluded'],
    ]);
  }

  /**
   * Adds the report and run operations.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The feed.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Collects the cacheability of the operations.
   *
   * @return array<string, array<string, mixed>>
   *   The operations.
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL) {
    $cacheability ??= new CacheableMetadata();
    $operations = parent::getDefaultOperations($entity, $cacheability);
    if (!$entity instanceof MerchantFeedInterface) {
      return $operations;
    }
    // Which runs are offered depends on the feed's settings.
    $cacheability->addCacheableDependency($entity);
    $parameters = ['commerce_merchant_feed' => $entity->id()];
    // No destination on these: a run ends on the feed's report, which
    // explains what was left out, rather than back on this list.
    $operations['report'] = [
      'title' => $this->t('Report'),
      'weight' => 20,
      'url' => Url::fromRoute('commerce_merchant_feed.report', $parameters),
    ];
    if ($entity->status() && $entity->getFormats()) {
      $operations['generate'] = [
        'title' => $this->t('Generate now'),
        'weight' => 30,
        'url' => Url::fromRoute('commerce_merchant_feed.run', $parameters + ['pipeline' => FeedRunner::PIPELINE_GENERATE]),
      ];
    }
    if ($entity->status()) {
      $operations['validate'] = [
        'title' => $this->t('Validate'),
        'weight' => 31,
        'url' => Url::fromRoute('commerce_merchant_feed.run', $parameters + ['pipeline' => FeedRunner::PIPELINE_VALIDATE]),
      ];
    }
    if ($entity->status() && $entity->isMerchantApiEnabled()) {
      $operations['push'] = [
        'title' => $this->t('Push now'),
        'weight' => 32,
        'url' => Url::fromRoute('commerce_merchant_feed.run', $parameters + ['pipeline' => FeedRunner::PIPELINE_PUSH]),
      ];
    }
    if ($entity->status() && $entity->isMerchantApiEnabled()) {
      $operations['status'] = [
        'title' => $this->t('Read Google status'),
        'weight' => 33,
        'url' => Url::fromRoute('commerce_merchant_feed.run', $parameters + ['pipeline' => FeedRunner::PIPELINE_STATUS]),
      ];
    }
    if ($entity->isMerchantApiEnabled()) {
      $operations['purge'] = [
        'title' => $this->t('Delete from Merchant Center'),
        'weight' => 40,
        'url' => Url::fromRoute('commerce_merchant_feed.run', $parameters + ['pipeline' => FeedRunner::PIPELINE_PURGE]),
      ];
    }
    return $operations;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render() {
    $build = parent::render();
    $build['table']['#caption'] = $this->t('Merchant feeds');
    $build['table']['#empty'] = $this->t('There are no merchant feeds yet.');
    $build['table'] = ScrollableTable::wrap($build['table'], $this->t('Merchant feeds'));
    $tags = [];
    foreach ($this->load() as $entity) {
      $tags[] = FeedRunner::statusCacheTag((string) $entity->id());
    }
    $build['#cache']['tags'] = array_merge($build['#cache']['tags'] ?? [], $tags);
    return $build;
  }

}

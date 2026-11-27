<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\QueueWorker;

use Drupal\commerce_merchant_feed\Run\ChangeSync;
use Drupal\commerce_merchant_feed\Run\ChangeTracker;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\RetryLaterException;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Processes one chunk of a merchant feed run, then queues the next.
 *
 * Only one item per run is ever in the queue, so the queue stays small and
 * chunks of a run are processed in order.
 *
 * Work waits when cron runs at the end of a logged-in visitor's request
 * (automated cron): a price resolver may still hold that visitor's prices in
 * memory from rendering the page, which the anonymous build cannot see. It
 * runs on the next cron in an anonymous request, or from Drush.
 */
#[QueueWorker(
  id: FeedRunner::QUEUE,
  title: new TranslatableMarkup('Merchant feed runs'),
  cron: ['time' => 120],
)]
final class FeedChunkWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Seconds work waits when cron runs in a logged-in visitor's request.
   */
  public const LOGGED_IN_DELAY = 300;

  /**
   * Constructs the worker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\commerce_merchant_feed\Run\ChangeSync $changeSync
   *   The change sync.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected FeedRunner $runner, protected QueueFactory $queueFactory, protected ChangeSync $changeSync, protected RequestStack $requestStack, protected LoggerInterface $logger) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the worker.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self($configuration, $plugin_id, $plugin_definition, $container->get('commerce_merchant_feed.runner'), $container->get('queue'), $container->get('commerce_merchant_feed.change_sync'), $container->get('request_stack'), $container->get('logger.channel.commerce_merchant_feed'));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || !isset($data['feed'], $data['pipeline'], $data['run_id'])) {
      return;
    }
    if ($this->inLoggedInRequest()) {
      throw new DelayedRequeueException(self::LOGGED_IN_DELAY, 'Merchant feed work waits for cron outside a logged-in visitor\'s request.');
    }
    try {
      $finished = $data['pipeline'] === ChangeTracker::PIPELINE
        ? $this->changeSync->process((string) $data['feed'])
        : $this->runner->processChunk((string) $data['feed'], (string) $data['pipeline'], (string) $data['run_id']);
    }
    catch (RetryLaterException $e) {
      // Leaves the item in the queue, untouched, until the delay passes.
      throw new DelayedRequeueException($e->delay, $e->getMessage(), 0, $e);
    }
    catch (\Throwable $e) {
      // Cron catches only \Exception: an \Error here would stop every other
      // queue and cron job on the site. The runner already ends broken runs,
      // so this is the change sync; its marks stay for the next push.
      $this->logger->error('Merchant feed %feed: @pipeline failed with @class in @file line @line.', [
        '%feed' => $data['feed'],
        '@pipeline' => $data['pipeline'],
        '@class' => get_class($e),
        '@file' => basename($e->getFile()),
        '@line' => $e->getLine(),
      ]);
      return;
    }
    if (!$finished) {
      $this->queueFactory->get(FeedRunner::QUEUE)->createItem($data);
    }
  }

  /**
   * Whether this process is serving a logged-in visitor's request.
   */
  protected function inLoggedInRequest(): bool {
    $request = $this->requestStack->getMainRequest();
    return $request !== NULL && $request->hasSession() && (int) $request->getSession()->get('uid') > 0;
  }

}

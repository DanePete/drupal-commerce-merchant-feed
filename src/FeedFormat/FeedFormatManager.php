<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\FeedFormat;

use Drupal\commerce_merchant_feed\Attribute\MerchantFeedFormat;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Discovers feed file format plugins.
 */
class FeedFormatManager extends DefaultPluginManager {

  /**
   * Constructs the manager.
   *
   * @param \Traversable<string, string> $namespaces
   *   Namespaces to search, keyed by namespace.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/MerchantFeedFormat', $namespaces, $module_handler, FeedFormatInterface::class, MerchantFeedFormat::class);
    $this->alterInfo('commerce_merchant_feed_format_info');
    $this->setCacheBackend($cache_backend, 'commerce_merchant_feed_format_plugins');
  }

  /**
   * Returns format labels keyed by plugin ID, for option lists.
   *
   * @return array<string, string>
   *   The labels.
   */
  public function getOptions(): array {
    $options = [];
    foreach ($this->getDefinitions() as $id => $definition) {
      $options[$id] = (string) $definition['label'];
    }
    return $options;
  }

  /**
   * Finds the format plugin ID serving a file name.
   */
  public function getIdByFilename(string $filename): ?string {
    foreach ($this->getDefinitions() as $id => $definition) {
      if ($definition['filename'] === $filename) {
        return $id;
      }
    }
    return NULL;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Availability;

use Drupal\commerce_merchant_feed\Attribute\AvailabilitySource;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Discovers availability source plugins.
 *
 * Plugins that integrate an optional module (Commerce Stock) declare it in
 * "requires" and are hidden while that module is not installed, so the feed
 * never depends on it.
 */
class AvailabilitySourceManager extends DefaultPluginManager {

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
    parent::__construct('Plugin/AvailabilitySource', $namespaces, $module_handler, AvailabilitySourceInterface::class, AvailabilitySource::class);
    $this->alterInfo('commerce_merchant_feed_availability_source_info');
    $this->setCacheBackend($cache_backend, 'commerce_merchant_feed_availability_source_plugins');
  }

  /**
   * Finds definitions, dropping those whose required modules are missing.
   *
   * @return array<string, array<string, mixed>>
   *   The definitions.
   */
  protected function findDefinitions(): array {
    $definitions = parent::findDefinitions();
    foreach ($definitions as $id => $definition) {
      foreach ($definition['requires'] ?? [] as $module) {
        if (!$this->moduleHandler->moduleExists($module)) {
          unset($definitions[$id]);
          break;
        }
      }
    }
    return $definitions;
  }

  /**
   * Returns plugin labels keyed by plugin ID, for option lists.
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

}

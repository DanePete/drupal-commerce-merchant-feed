<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\AvailabilitySource;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Attribute\AvailabilitySource;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceBase;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_stock\StockServiceManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reads availability from Commerce Stock.
 *
 * Offered only while commerce_stock is installed: the manager drops the
 * definition otherwise, so this class is never loaded without that module.
 */
#[AvailabilitySource(
  id: 'commerce_stock',
  label: new TranslatableMarkup('Commerce Stock'),
  description: new TranslatableMarkup('Available stock at the locations Commerce Stock assigns to the feed store. Zero or less is out of stock.'),
  requires: ['commerce_stock'],
)]
final class CommerceStock extends AvailabilitySourceBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\commerce_stock\StockServiceManagerInterface $stockServiceManager
   *   The stock service manager.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected StockServiceManagerInterface $stockServiceManager) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the plugin.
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
    return new self($configuration, $plugin_id, $plugin_definition, $container->get('commerce_stock.service_manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return ['zero_availability' => 'out_of_stock'];
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies(): array {
    return ['module' => ['commerce_stock']];
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailability(ProductVariationInterface $variation, Context $context): string {
    $service = $this->stockServiceManager->getService($variation);
    $checker = $service->getStockChecker();
    if ($checker->getIsAlwaysInStock($variation)) {
      return 'in_stock';
    }
    $locations = $service->getConfiguration()->getAvailabilityLocations($context, $variation);
    $level = $checker->getTotalAvailableStockLevel($variation, $locations);
    if ($level > 0) {
      return 'in_stock';
    }
    $zero = $this->configuration['zero_availability'];
    return in_array($zero, AvailabilitySourceInterface::VALUES, TRUE) ? $zero : 'out_of_stock';
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['zero_availability'] = [
      '#type' => 'select',
      '#title' => new TranslatableMarkup('When no stock is available'),
      '#options' => [
        'out_of_stock' => new TranslatableMarkup('Out of stock'),
        'backorder' => new TranslatableMarkup('Backorder'),
        'preorder' => new TranslatableMarkup('Preorder'),
      ],
      '#default_value' => $this->configuration['zero_availability'],
      '#description' => new TranslatableMarkup('Backorder and preorder need an availability date mapped, or Google rejects the item.'),
    ];
    return $form;
  }

}

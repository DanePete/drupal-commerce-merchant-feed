<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Availability;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Base class for availability sources.
 */
abstract class AvailabilitySourceBase extends PluginBase implements AvailabilitySourceInterface {

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->setConfiguration($configuration);
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return (string) $this->pluginDefinition['label'];
  }

  /**
   * Returns the plugin configuration.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  public function getConfiguration(): array {
    return $this->configuration;
  }

  /**
   * Sets the plugin configuration, filling in defaults.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   */
  public function setConfiguration(array $configuration): void {
    $this->configuration = $configuration + $this->defaultConfiguration();
  }

  /**
   * Returns the default configuration.
   *
   * @return array<string, mixed>
   *   The defaults.
   */
  public function defaultConfiguration(): array {
    return [];
  }

  /**
   * Returns the plugin's configuration dependencies.
   *
   * @return array<string, string[]>
   *   Dependencies keyed by type.
   */
  public function calculateDependencies(): array {
    return [];
  }

  /**
   * Builds the plugin's settings form.
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   *
   * @return array<mixed>
   *   The subform.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * Validates the plugin's settings form.
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Copies the plugin's submitted settings into its configuration.
   *
   * @param array<mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    foreach (array_keys($this->defaultConfiguration()) as $key) {
      if ($form_state->hasValue($key)) {
        $this->configuration[$key] = $form_state->getValue($key);
      }
    }
  }

  /**
   * Returns availability options for selects, labelled for administrators.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The options.
   */
  protected function availabilityOptions(): array {
    return [
      'in_stock' => new TranslatableMarkup('In stock'),
      'out_of_stock' => new TranslatableMarkup('Out of stock'),
      'preorder' => new TranslatableMarkup('Preorder'),
      'backorder' => new TranslatableMarkup('Backorder'),
    ];
  }

}

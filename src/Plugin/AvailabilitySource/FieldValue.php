<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\AvailabilitySource;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Attribute\AvailabilitySource;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceBase;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\field\FieldStorageConfigInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reads availability from a field on the variation.
 *
 * Boolean fields map on to in/out of stock, number fields count stock (more
 * than zero is in stock), and list or text fields go through a value map.
 */
#[AvailabilitySource(
  id: 'field',
  label: new TranslatableMarkup('A variation field'),
  description: new TranslatableMarkup('A boolean, number, list or text field on the variation.'),
)]
final class FieldValue extends AvailabilitySourceBase implements ContainerFactoryPluginInterface {

  /**
   * Field types this source can read.
   */
  public const FIELD_TYPES = ['boolean', 'integer', 'decimal', 'float', 'list_string', 'list_integer', 'string'];

  /**
   * Base fields that never hold availability.
   */
  private const EXCLUDED_FIELDS = ['status', 'default_langcode', 'variation_id', 'product_id'];

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, protected EntityFieldManagerInterface $entityFieldManager) {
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
    return new self($configuration, $plugin_id, $plugin_definition, $container->get('entity_field.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'field_name' => '',
      'value_map' => [],
      'fallback' => 'out_of_stock',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailability(ProductVariationInterface $variation, Context $context): string {
    $field_name = (string) $this->configuration['field_name'];
    $fallback = in_array($this->configuration['fallback'], AvailabilitySourceInterface::VALUES, TRUE) ? $this->configuration['fallback'] : 'out_of_stock';
    if ($field_name === '' || !$variation->hasField($field_name) || $variation->get($field_name)->isEmpty()) {
      return $fallback;
    }
    $field = $variation->get($field_name);
    $raw = $field->first()?->getValue()['value'] ?? NULL;
    $raw = is_scalar($raw) ? (string) $raw : '';

    foreach ((array) $this->configuration['value_map'] as $entry) {
      if (isset($entry['value'], $entry['availability']) && (string) $entry['value'] === $raw && in_array($entry['availability'], AvailabilitySourceInterface::VALUES, TRUE)) {
        return $entry['availability'];
      }
    }

    $type = $field->getFieldDefinition()->getType();
    if ($type === 'boolean') {
      return $raw === '1' ? 'in_stock' : $fallback;
    }
    if (in_array($type, ['integer', 'decimal', 'float'], TRUE)) {
      return is_numeric($raw) && (float) $raw > 0 ? 'in_stock' : $fallback;
    }
    // A text or list value that already is a Google keyword passes through.
    return in_array($raw, AvailabilitySourceInterface::VALUES, TRUE) ? $raw : $fallback;
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies(): array {
    $storage = $this->entityFieldManager->getFieldStorageDefinitions('commerce_product_variation')[$this->configuration['field_name']] ?? NULL;
    if ($storage instanceof FieldStorageConfigInterface) {
      return ['config' => [$storage->getConfigDependencyName()]];
    }
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    foreach ($this->entityFieldManager->getFieldStorageDefinitions('commerce_product_variation') as $name => $storage) {
      if (in_array($storage->getType(), self::FIELD_TYPES, TRUE) && !in_array($name, self::EXCLUDED_FIELDS, TRUE)) {
        $options[$name] = $storage->getLabel() . ' (' . $name . ')';
      }
    }
    asort($options);
    $form['field_name'] = [
      '#type' => 'select',
      '#title' => new TranslatableMarkup('Field'),
      '#options' => $options,
      '#empty_option' => new TranslatableMarkup('- Select -'),
      '#default_value' => $this->configuration['field_name'],
      '#description' => new TranslatableMarkup('Boolean: checked is in stock. Number: more than zero is in stock. List or text: matched against the value map, or used directly when it already is an availability keyword.'),
    ];
    $lines = [];
    foreach ((array) $this->configuration['value_map'] as $entry) {
      $lines[] = $entry['value'] . '|' . $entry['availability'];
    }
    $form['value_map'] = [
      '#type' => 'textarea',
      '#title' => new TranslatableMarkup('Value map'),
      '#default_value' => implode("\n", $lines),
      '#rows' => 4,
      '#description' => new TranslatableMarkup('One per line: <code>stored value|availability</code>, where availability is one of in_stock, out_of_stock, preorder or backorder.'),
    ];
    $form['fallback'] = [
      '#type' => 'select',
      '#title' => new TranslatableMarkup('Otherwise'),
      '#options' => $this->availabilityOptions(),
      '#default_value' => $this->configuration['fallback'],
      '#description' => new TranslatableMarkup('Used when the field is empty, zero, unchecked or holds an unmapped value.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('field_name') === '' || $form_state->getValue('field_name') === NULL) {
      $form_state->setError($form['field_name'], new TranslatableMarkup('Choose the field that holds availability.'));
    }
    foreach ($this->parseValueMap((string) $form_state->getValue('value_map')) as $line => $entry) {
      if ($entry === NULL) {
        $form_state->setError($form['value_map'], new TranslatableMarkup('Line @line of the value map is not in the form <code>stored value|availability</code> with a known availability.', ['@line' => $line + 1]));
        return;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['field_name'] = (string) $form_state->getValue('field_name');
    $this->configuration['fallback'] = (string) $form_state->getValue('fallback');
    $this->configuration['value_map'] = array_values(array_filter($this->parseValueMap((string) $form_state->getValue('value_map'))));
  }

  /**
   * Parses value map lines; an invalid line parses to NULL.
   *
   * @return array<int, array{value: string, availability: string}|null>
   *   The entries keyed by line index.
   */
  private function parseValueMap(string $text): array {
    $entries = [];
    foreach (preg_split('/\R/', trim($text)) ?: [] as $index => $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $parts = array_map('trim', explode('|', $line));
      $entries[$index] = count($parts) === 2 && $parts[0] !== '' && in_array($parts[1], AvailabilitySourceInterface::VALUES, TRUE)
        ? ['value' => $parts[0], 'availability' => $parts[1]]
        : NULL;
    }
    return $entries;
  }

}

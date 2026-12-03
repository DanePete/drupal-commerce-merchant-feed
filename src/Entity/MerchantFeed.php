<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Entity;

use CommerceGuys\Addressing\Exception\UnknownCountryException;
use Drupal\commerce_merchant_feed\Form\MerchantFeedForm;
use Drupal\commerce_merchant_feed\MerchantFeedListBuilder;
use Drupal\Component\Plugin\DependentPluginInterface;
use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\commerce_store\StoreStorageInterface;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\field\FieldStorageConfigInterface;

/**
 * Defines the merchant feed configuration entity.
 */
#[ConfigEntityType(
  id: 'commerce_merchant_feed',
  label: new TranslatableMarkup('Merchant feed'),
  label_collection: new TranslatableMarkup('Merchant feeds'),
  label_singular: new TranslatableMarkup('merchant feed'),
  label_plural: new TranslatableMarkup('merchant feeds'),
  config_prefix: 'feed',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
  ],
  handlers: [
    'list_builder' => MerchantFeedListBuilder::class,
    'form' => [
      'add' => MerchantFeedForm::class,
      'edit' => MerchantFeedForm::class,
      'delete' => EntityDeleteForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/config/merchant-feeds',
    'add-form' => '/admin/commerce/config/merchant-feeds/add',
    'edit-form' => '/admin/commerce/config/merchant-feeds/{commerce_merchant_feed}',
    'delete-form' => '/admin/commerce/config/merchant-feeds/{commerce_merchant_feed}/delete',
  ],
  admin_permission: 'administer commerce_merchant_feed',
  label_count: [
    'singular' => '@count merchant feed',
    'plural' => '@count merchant feeds',
  ],
  config_export: [
    'id',
    'label',
    'description',
    'store',
    'product_types',
    'content_language',
    'target_country',
    'feed_label',
    'currency_code',
    'site_url',
    'seller_name',
    'formats',
    'file_scheme',
    'access_key',
    'mapping',
    'availability',
    'price',
    'shipping',
    'image_style',
    'merchant_api',
    'batch_size',
    'interval',
  ],
)]
class MerchantFeed extends ConfigEntityBase implements MerchantFeedInterface {

  /**
   * Days after which an unchanged product is sent again.
   *
   * Google expires products not updated for 30 days.
   */
  public const DEFAULT_REFRESH_DAYS = 20;

  /**
   * The longest refresh age: products must be re-sent before day 30.
   */
  public const MAX_REFRESH_DAYS = 29;

  /**
   * The share of pushed products one run may delete without confirmation.
   */
  public const DEFAULT_MAX_DELETE_PERCENT = 10;

  /**
   * Deletions always allowed in one run, however small the catalog.
   */
  public const DEFAULT_MAX_DELETE_ITEMS = 3;

  /**
   * The machine name.
   */
  protected ?string $id = NULL;

  /**
   * The label.
   */
  protected ?string $label = NULL;

  /**
   * The channel description.
   */
  protected string $description = '';

  /**
   * The store UUID.
   */
  protected string $store = '';

  /**
   * Product type IDs, empty for all.
   *
   * @var string[]
   */
  protected array $product_types = [];

  /**
   * The Drupal language code of the item text.
   */
  protected string $content_language = '';

  /**
   * The target country.
   */
  protected string $target_country = '';

  /**
   * The Merchant Center feed label; empty means the target country.
   */
  protected string $feed_label = '';

  /**
   * The feed currency.
   */
  protected string $currency_code = '';

  /**
   * The site origin.
   */
  protected string $site_url = '';

  /**
   * The seller name.
   */
  protected string $seller_name = '';

  /**
   * Enabled format plugin IDs.
   *
   * @var string[]
   */
  protected array $formats = ['google_xml'];

  /**
   * The file scheme.
   */
  protected string $file_scheme = 'private';

  /**
   * The download token Key ID.
   */
  protected ?string $access_key = NULL;

  /**
   * The attribute mapping: source and, for fixed values, value.
   *
   * @var array<string, array<string, string>>
   */
  protected array $mapping = [];

  /**
   * The availability source settings: plugin and configuration.
   *
   * @var array<string, mixed>
   */
  protected array $availability = [
    'plugin' => 'always_in_stock',
    'configuration' => [],
  ];

  /**
   * The price settings: use_list_price, probe and adjustments.
   *
   * @var array<string, mixed>
   */
  protected array $price = [
    'use_list_price' => FALSE,
    'probe' => FALSE,
    'adjustments' => [],
  ];

  /**
   * The shipping settings.
   *
   * Keys: handling_min, handling_max, transit_min, transit_max (business
   * days or NULL), override (bool), override_service and override_price.
   *
   * @var array<string, mixed>
   */
  protected array $shipping = [
    'handling_min' => NULL,
    'handling_max' => NULL,
    'transit_min' => NULL,
    'transit_max' => NULL,
    'override' => FALSE,
    'override_service' => '',
    'override_price' => '',
  ];

  /**
   * The image style ID.
   */
  protected ?string $image_style = NULL;

  /**
   * The Merchant API settings.
   *
   * Keys: enabled, account_id, data_source_id, credentials_key,
   * push_on_save, refresh_days, max_delete_percent and max_delete_items.
   *
   * @var array<string, mixed>
   */
  protected array $merchant_api = [
    'enabled' => FALSE,
    'account_id' => '',
    'data_source_id' => '',
    'credentials_key' => NULL,
    'push_on_save' => TRUE,
    'refresh_days' => self::DEFAULT_REFRESH_DAYS,
    'max_delete_percent' => self::DEFAULT_MAX_DELETE_PERCENT,
    'max_delete_items' => self::DEFAULT_MAX_DELETE_ITEMS,
  ];

  /**
   * Variations per batch.
   */
  protected int $batch_size = 100;

  /**
   * Seconds between regenerations.
   */
  protected int $interval = 86400;

  /**
   * {@inheritdoc}
   */
  public function getStoreUuid(): string {
    return $this->store;
  }

  /**
   * {@inheritdoc}
   */
  public function getProductTypes(): array {
    return array_values($this->product_types);
  }

  /**
   * {@inheritdoc}
   */
  public function getContentLanguage(): string {
    return $this->content_language;
  }

  /**
   * {@inheritdoc}
   */
  public function getGoogleContentLanguage(): string {
    return strtolower(explode('-', $this->content_language)[0]);
  }

  /**
   * {@inheritdoc}
   */
  public function getTargetCountry(): string {
    return strtoupper($this->target_country);
  }

  /**
   * {@inheritdoc}
   */
  public function getFeedLabel(): string {
    return $this->feed_label !== '' ? $this->feed_label : $this->getTargetCountry();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrencyCode(): string {
    return strtoupper($this->currency_code);
  }

  /**
   * {@inheritdoc}
   */
  public function getSiteUrl(): string {
    return rtrim($this->site_url, '/');
  }

  /**
   * {@inheritdoc}
   */
  public function getSellerName(): string {
    return $this->seller_name;
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return $this->description;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormats(): array {
    return array_values($this->formats);
  }

  /**
   * {@inheritdoc}
   */
  public function getFileScheme(): string {
    return $this->file_scheme;
  }

  /**
   * {@inheritdoc}
   */
  public function getFileDirectory(): string {
    return $this->file_scheme . '://commerce_merchant_feed/' . $this->id();
  }

  /**
   * {@inheritdoc}
   */
  public function getAccessKeyId(): ?string {
    return $this->access_key ?: NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getMapping(): array {
    return $this->mapping;
  }

  /**
   * {@inheritdoc}
   */
  public function getAttributeSource(string $attribute): ?array {
    $entry = $this->mapping[$attribute] ?? NULL;
    if (!is_array($entry) || empty($entry['source'])) {
      return NULL;
    }
    return $entry;
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailabilityPluginId(): string {
    return (string) ($this->availability['plugin'] ?? 'always_in_stock');
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailabilityConfiguration(): array {
    $configuration = $this->availability['configuration'] ?? [];
    return is_array($configuration) ? $configuration : [];
  }

  /**
   * {@inheritdoc}
   */
  public function useListPrice(): bool {
    return (bool) ($this->price['use_list_price'] ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function isPriceProbeEnabled(): bool {
    return (bool) ($this->price['probe'] ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function getPriceAdjustmentTypes(): array {
    return array_values(array_filter(array_map('strval', (array) ($this->price['adjustments'] ?? []))));
  }

  /**
   * {@inheritdoc}
   */
  public function getShippingSettings(): array {
    $days = static fn (mixed $value): ?int => is_numeric($value) && $value >= 0 ? (int) $value : NULL;
    return [
      'handling_min' => $days($this->shipping['handling_min'] ?? NULL),
      'handling_max' => $days($this->shipping['handling_max'] ?? NULL),
      'transit_min' => $days($this->shipping['transit_min'] ?? NULL),
      'transit_max' => $days($this->shipping['transit_max'] ?? NULL),
      'override' => (bool) ($this->shipping['override'] ?? FALSE),
      'override_service' => (string) ($this->shipping['override_service'] ?? ''),
      'override_price' => (string) ($this->shipping['override_price'] ?? ''),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getImageStyle(): ?string {
    return $this->image_style ?: NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function isMerchantApiEnabled(): bool {
    return !empty($this->merchant_api['enabled']);
  }

  /**
   * {@inheritdoc}
   */
  public function isPushOnSave(): bool {
    return (bool) ($this->merchant_api['push_on_save'] ?? TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getRefreshDays(): int {
    $days = (int) ($this->merchant_api['refresh_days'] ?? self::DEFAULT_REFRESH_DAYS);
    return max(1, min(self::MAX_REFRESH_DAYS, $days));
  }

  /**
   * {@inheritdoc}
   */
  public function getDeletionLimit(int $pushed): int {
    $percent = (int) ($this->merchant_api['max_delete_percent'] ?? self::DEFAULT_MAX_DELETE_PERCENT);
    if ($percent >= 100) {
      return PHP_INT_MAX;
    }
    $floor = max(0, (int) ($this->merchant_api['max_delete_items'] ?? self::DEFAULT_MAX_DELETE_ITEMS));
    return max($floor, intdiv(max(0, $percent) * $pushed, 100));
  }

  /**
   * {@inheritdoc}
   */
  public function getMerchantAccountId(): string {
    return (string) ($this->merchant_api['account_id'] ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getDataSourceName(): string {
    $account = $this->getMerchantAccountId();
    $data_source = (string) ($this->merchant_api['data_source_id'] ?? '');
    if ($account === '' || $data_source === '') {
      return '';
    }
    return 'accounts/' . $account . '/dataSources/' . $data_source;
  }

  /**
   * {@inheritdoc}
   */
  public function getCredentialsKeyId(): ?string {
    $key = $this->merchant_api['credentials_key'] ?? NULL;
    return is_string($key) && $key !== '' ? $key : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getBatchSize(): int {
    return max(1, min(1000, $this->batch_size));
  }

  /**
   * {@inheritdoc}
   */
  public function getInterval(): int {
    return max(0, $this->interval);
  }

  /**
   * {@inheritdoc}
   *
   * A new feed starts from the site rather than from fixed values: the
   * default language, the default store, and that store's country and
   * currency (or the site's default country and its currency), so a shop
   * anywhere gets a feed that matches it; and stock levels when Commerce
   * Stock is installed.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The feed storage.
   * @param array<mixed> $values
   *   The values the feed is created with, keyed by property.
   */
  public static function preCreate(EntityStorageInterface $storage, array &$values): void {
    parent::preCreate($storage, $values);
    $values += ['content_language' => \Drupal::languageManager()->getDefaultLanguage()->getId()];
    // Stock levels, when the site keeps them, rather than "always in stock".
    if (!isset($values['availability']) && \Drupal::service('plugin.manager.commerce_merchant_feed.availability_source')->hasDefinition('commerce_stock')) {
      $values['availability'] = [
        'plugin' => 'commerce_stock',
        'configuration' => ['zero_availability' => 'out_of_stock'],
      ];
    }

    $store_storage = \Drupal::entityTypeManager()->getStorage('commerce_store');
    $store = empty($values['store'])
      ? ($store_storage instanceof StoreStorageInterface ? $store_storage->loadDefault() : NULL)
      : \Drupal::service('entity.repository')->loadEntityByUuid('commerce_store', $values['store']);
    if ($store instanceof StoreInterface) {
      $values += ['store' => $store->uuid()];
      if (!$store->get('address')->isEmpty()) {
        $values += ['target_country' => (string) $store->getAddress()->getCountryCode()];
      }
      $values += ['currency_code' => (string) $store->getDefaultCurrencyCode()];
    }

    $values += ['target_country' => (string) \Drupal::config('system.date')->get('country.default')];
    if (empty($values['currency_code']) && !empty($values['target_country'])) {
      try {
        $values['currency_code'] = (string) \Drupal::service('address.country_repository')->get($values['target_country'])->getCurrencyCode();
      }
      catch (UnknownCountryException) {
        // Leave it empty: the feed form requires a currency.
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies() {
    parent::calculateDependencies();
    $entity_type_manager = $this->entityTypeManager();

    foreach ($this->getProductTypes() as $product_type_id) {
      $product_type = $entity_type_manager->getStorage('commerce_product_type')->load($product_type_id);
      if ($product_type) {
        $this->addDependency('config', $product_type->getConfigDependencyName());
      }
    }

    if ($this->store !== '') {
      $store = \Drupal::service('entity.repository')->loadEntityByUuid('commerce_store', $this->store);
      if ($store) {
        $this->addDependency('content', $store->getConfigDependencyName());
      }
    }

    foreach (array_filter([$this->getAccessKeyId(), $this->getCredentialsKeyId()]) as $key_id) {
      $key = $entity_type_manager->getStorage('key')->load($key_id);
      if ($key) {
        $this->addDependency('config', $key->getConfigDependencyName());
      }
    }

    if (($style_id = $this->getImageStyle()) && $entity_type_manager->hasDefinition('image_style')) {
      $style = $entity_type_manager->getStorage('image_style')->load($style_id);
      if ($style) {
        $this->addDependency('config', $style->getConfigDependencyName());
      }
    }

    foreach ($this->getMappedFieldStorages() as $field_storage) {
      $this->addDependency('config', $field_storage->getConfigDependencyName());
    }

    $manager = \Drupal::service('plugin.manager.commerce_merchant_feed.availability_source');
    if ($manager->hasDefinition($this->getAvailabilityPluginId())) {
      $definition = $manager->getDefinition($this->getAvailabilityPluginId());
      $this->addDependency('module', $definition['provider']);
      $plugin = $manager->createInstance($this->getAvailabilityPluginId(), $this->getAvailabilityConfiguration());
      if ($plugin instanceof DependentPluginInterface) {
        $this->addDependencies($plugin->calculateDependencies());
      }
    }

    $format_manager = \Drupal::service('plugin.manager.commerce_merchant_feed.format');
    foreach ($this->getFormats() as $format_id) {
      if ($format_manager->hasDefinition($format_id)) {
        $this->addDependency('module', $format_manager->getDefinition($format_id)['provider']);
      }
    }

    return $this;
  }

  /**
   * Repairs the feed when something it depends on is deleted.
   *
   * @param array<string, mixed> $dependencies
   *   The dependencies being removed, keyed by type.
   *
   * @return bool
   *   TRUE when the feed changed and should be saved rather than deleted.
   */
  public function onDependencyRemoval(array $dependencies) {
    $changed = parent::onDependencyRemoval($dependencies);
    $removed_config = $dependencies['config'] ?? [];
    $removed_names = [];
    foreach ($removed_config as $entity) {
      if (is_object($entity) && method_exists($entity, 'getConfigDependencyName')) {
        $removed_names[] = $entity->getConfigDependencyName();
      }
    }

    $had_product_types = $this->product_types !== [];
    foreach ($this->product_types as $delta => $product_type_id) {
      if (in_array('commerce_product.commerce_product_type.' . $product_type_id, $removed_names, TRUE)) {
        unset($this->product_types[$delta]);
        $changed = TRUE;
      }
    }
    $this->product_types = array_values($this->product_types);
    if ($had_product_types && $this->product_types === []) {
      // No product types means every type: rather than start publishing the
      // whole catalog of the store, the feed stops until an admin decides.
      $this->disableAfterRemoval('its last product type was deleted');
    }

    if ($this->getAccessKeyId() && in_array('key.key.' . $this->getAccessKeyId(), $removed_names, TRUE)) {
      $this->access_key = NULL;
      $changed = TRUE;
    }
    if ($this->getCredentialsKeyId() && in_array('key.key.' . $this->getCredentialsKeyId(), $removed_names, TRUE)) {
      // Without credentials the push cannot run; disable it rather than
      // deleting the whole feed.
      $this->merchant_api['credentials_key'] = NULL;
      $this->merchant_api['enabled'] = FALSE;
      $changed = TRUE;
    }
    if ($this->getImageStyle() && in_array('image.style.' . $this->getImageStyle(), $removed_names, TRUE)) {
      $this->image_style = NULL;
      $changed = TRUE;
    }

    foreach ($this->getMappedFieldStorages() as $attribute => $field_storage) {
      if (in_array($field_storage->getConfigDependencyName(), $removed_names, TRUE)) {
        unset($this->mapping[$attribute]);
        $changed = TRUE;
      }
    }

    // Likewise when the module the availability source needs is uninstalled
    // (Commerce Stock): deleting the feed would delete its files and the
    // record of what it pushed, leaving Merchant Center's copies unmanaged.
    $removed_modules = $dependencies['module'] ?? [];
    $manager = \Drupal::service('plugin.manager.commerce_merchant_feed.availability_source');
    if ($removed_modules && $manager->hasDefinition($this->getAvailabilityPluginId())) {
      $definition = $manager->getDefinition($this->getAvailabilityPluginId());
      if (array_intersect(array_merge([$definition['provider']], (array) ($definition['requires'] ?? [])), $removed_modules)) {
        $this->availability = ['plugin' => 'always_in_stock', 'configuration' => []];
        $this->disableAfterRemoval('the module its availability comes from was uninstalled');
        $changed = TRUE;
      }
    }

    $availability_field = $this->getAvailabilityConfiguration()['field_name'] ?? NULL;
    if ($availability_field && in_array('field.storage.commerce_product_variation.' . $availability_field, $removed_names, TRUE)) {
      // Without the field nothing says what is in stock; calling every
      // product in stock would publish wrong availability, so the feed stops
      // until an admin chooses another source.
      $this->availability = ['plugin' => 'always_in_stock', 'configuration' => []];
      $this->disableAfterRemoval('its availability field was deleted');
      $changed = TRUE;
    }

    return $changed;
  }

  /**
   * Disables the feed after a dependency removal it cannot repair safely.
   *
   * @param string $reason
   *   Why, for the log.
   */
  protected function disableAfterRemoval(string $reason): void {
    if ($this->status()) {
      $this->setStatus(FALSE);
      \Drupal::logger('commerce_merchant_feed')->warning('Merchant feed %feed was disabled because @reason. Check its settings and enable it again.', [
        '%feed' => $this->id(),
        '@reason' => $reason,
      ]);
    }
  }

  /**
   * Returns the configurable field storages the mapping reads from.
   *
   * @return array<string, \Drupal\field\FieldStorageConfigInterface>
   *   Field storages keyed by the attribute that reads them.
   */
  protected function getMappedFieldStorages(): array {
    $storages = [];
    if (!$this->entityTypeManager()->hasDefinition('field_storage_config')) {
      return $storages;
    }
    $storage = $this->entityTypeManager()->getStorage('field_storage_config');
    foreach ($this->mapping as $attribute => $entry) {
      $source = (string) ($entry['source'] ?? '');
      if (!preg_match('/^(variation|product):(.+)$/', $source, $matches)) {
        continue;
      }
      $entity_type_id = $matches[1] === 'variation' ? 'commerce_product_variation' : 'commerce_product';
      $field_storage = $storage->load($entity_type_id . '.' . $matches[2]);
      if ($field_storage instanceof FieldStorageConfigInterface) {
        $storages[$attribute] = $field_storage;
      }
    }
    return $storages;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Entity;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * A product feed for one store, language and target country.
 */
interface MerchantFeedInterface extends ConfigEntityInterface {

  /**
   * Generation is started only by an operator or Drush, never by cron.
   */
  public const INTERVAL_MANUAL = 0;

  /**
   * Returns the UUID of the store whose products and prices the feed carries.
   */
  public function getStoreUuid(): string;

  /**
   * Returns the product type IDs to include; empty means every type.
   *
   * @return string[]
   *   The product type IDs.
   */
  public function getProductTypes(): array;

  /**
   * Returns the Drupal language code the item text is taken in.
   */
  public function getContentLanguage(): string;

  /**
   * Returns the ISO 639-1 language code Google expects, e.g. "pt" for "pt-br".
   */
  public function getGoogleContentLanguage(): string;

  /**
   * Returns the ISO 3166-1 alpha-2 country the feed targets, e.g. "US".
   */
  public function getTargetCountry(): string;

  /**
   * Returns the Merchant Center feed label (defaults to the target country).
   */
  public function getFeedLabel(): string;

  /**
   * Returns the ISO 4217 currency every syndicated price must be in.
   */
  public function getCurrencyCode(): string;

  /**
   * Returns the site origin used for links and images, without a slash.
   */
  public function getSiteUrl(): string;

  /**
   * Returns the seller name for formats that carry one.
   */
  public function getSellerName(): string;

  /**
   * Returns the feed description written into the XML channel.
   */
  public function getDescription(): string;

  /**
   * Returns the enabled file format plugin IDs.
   *
   * @return string[]
   *   The plugin IDs.
   */
  public function getFormats(): array;

  /**
   * Returns the stream wrapper scheme feed files are written to.
   */
  public function getFileScheme(): string;

  /**
   * Returns the directory URI holding this feed's files.
   */
  public function getFileDirectory(): string;

  /**
   * Returns the Key entity ID holding the download token, if any.
   */
  public function getAccessKeyId(): ?string;

  /**
   * Returns the attribute mapping, keyed by attribute name.
   *
   * @return array<string, array{source: string, value?: string}>
   *   Each entry names a source ("variation:field_x", "product:body",
   *   "static", "computed:...") and, for "static", the value.
   */
  public function getMapping(): array;

  /**
   * Returns the source for one attribute, or NULL when unmapped.
   *
   * @return array{source: string, value?: string}|null
   *   The mapping entry.
   */
  public function getAttributeSource(string $attribute): ?array;

  /**
   * Returns the availability source plugin ID.
   */
  public function getAvailabilityPluginId(): string;

  /**
   * Returns the availability source plugin configuration.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  public function getAvailabilityConfiguration(): array;

  /**
   * Whether a list price above the resolved price makes the latter a sale.
   */
  public function useListPrice(): bool;

  /**
   * Whether to report prices that change for a logged-in account.
   */
  public function isPriceProbeEnabled(): bool;

  /**
   * Returns the order adjustment types the published price includes.
   *
   * @return list<string>
   *   Commerce adjustment types, such as "promotion"; empty for the resolved
   *   price alone.
   */
  public function getPriceAdjustmentTypes(): array;

  /**
   * Returns the shipping time and override settings.
   *
   * @return array{handling_min: int|null, handling_max: int|null, transit_min: int|null, transit_max: int|null, override: bool, override_service: string, override_price: string}
   *   The settings.
   */
  public function getShippingSettings(): array;

  /**
   * Returns the image style ID for image links, or NULL for originals.
   */
  public function getImageStyle(): ?string;

  /**
   * Whether products are pushed to the Merchant API.
   */
  public function isMerchantApiEnabled(): bool;

  /**
   * Whether saved products are pushed soon after saving, not only on schedule.
   */
  public function isPushOnSave(): bool;

  /**
   * Returns the days after which an unchanged product is sent again.
   */
  public function getRefreshDays(): int;

  /**
   * Returns how many products one run may delete from Merchant Center.
   *
   * @param int $pushed
   *   How many products the feed has in Merchant Center.
   */
  public function getDeletionLimit(int $pushed): int;

  /**
   * Returns the Merchant Center account ID.
   */
  public function getMerchantAccountId(): string;

  /**
   * Returns the Merchant API data source resource name.
   *
   * @return string
   *   For example "accounts/123/dataSources/456".
   */
  public function getDataSourceName(): string;

  /**
   * Returns the Key entity ID holding the service account JSON.
   */
  public function getCredentialsKeyId(): ?string;

  /**
   * Returns how many variations one batch, queue item or API call handles.
   */
  public function getBatchSize(): int;

  /**
   * Returns seconds between automatic regenerations, 0 for manual only.
   */
  public function getInterval(): int;

}

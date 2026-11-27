<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Functional;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\commerce_store\StoreCreationTrait;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\key\Entity\Key;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\commerce_merchant_feed\Traits\ServiceAccountKeyTrait;
use Drupal\user\Entity\Role;

/**
 * Sets up a made-up store for browser tests.
 */
abstract class MerchantFeedBrowserTestBase extends BrowserTestBase {

  use ServiceAccountKeyTrait;
  use StoreCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'block',
    'image',
    'commerce_product',
    'commerce_merchant_feed',
    'commerce_merchant_feed_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The store.
   */
  protected StoreInterface $store;

  /**
   * A counter for made-up SKUs.
   */
  protected int $skuCounter = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->store = $this->createStore('Acme Anvils', 'shop@example.test');
    Role::load(AnonymousUserSession::ANONYMOUS_ROLE)->grantPermission('view commerce_product')->save();
    FieldStorageConfig::create([
      'entity_type' => 'commerce_product',
      'field_name' => 'field_brand',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'commerce_product',
      'bundle' => 'default',
      'field_name' => 'field_brand',
      'label' => 'Brand',
    ])->save();
    FieldStorageConfig::create([
      'entity_type' => 'commerce_product',
      'field_name' => 'field_image',
      'type' => 'image',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'entity_type' => 'commerce_product',
      'bundle' => 'default',
      'field_name' => 'field_image',
      'label' => 'Images',
    ])->save();
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('local_actions_block');
  }

  /**
   * Creates a single-variation product.
   *
   * @param array<string, mixed> $values
   *   Product values on top of the defaults.
   */
  protected function createProduct(array $values = []): ProductInterface {
    $this->skuCounter++;
    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => sprintf('ACME-%04d', $this->skuCounter),
      'price' => new Price('19.99', 'USD'),
      'status' => TRUE,
    ]);
    $variation->save();
    $uri = 'public://anvil-' . $this->skuCounter . '.png';
    file_put_contents($uri, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $file = File::create(['uri' => $uri, 'status' => 1]);
    $file->save();
    $product = Product::create($values + [
      'type' => 'default',
      'title' => 'Acme anvil ' . $this->skuCounter,
      'body' => ['value' => 'A made-up anvil.', 'format' => 'plain_text'],
      'stores' => [$this->store],
      'variations' => [$variation],
      'field_brand' => 'Acme',
      'field_image' => [['target_id' => $file->id(), 'alt' => 'Anvil']],
      'status' => TRUE,
    ]);
    $product->save();
    return $product;
  }

  /**
   * Creates and saves a feed.
   *
   * @param array<string, mixed> $values
   *   Values on top of the defaults.
   */
  protected function createFeed(array $values = []): MerchantFeedInterface {
    $feed = MerchantFeed::create($values + [
      'id' => 'acme_us',
      'label' => 'Acme US',
      'store' => $this->store->uuid(),
      'content_language' => 'en',
      'target_country' => 'US',
      'currency_code' => 'USD',
      'site_url' => 'https://shop.example.test',
      'formats' => ['google_xml', 'google_tsv'],
      'file_scheme' => 'public',
      'mapping' => [
        'title' => ['source' => 'variation:title'],
        'description' => ['source' => 'product:body'],
        'image_link' => ['source' => 'product:field_image'],
        'brand' => ['source' => 'product:field_brand'],
        'condition' => ['source' => 'static', 'value' => 'new'],
      ],
      'interval' => 0,
    ]);
    $feed->save();
    return $feed;
  }

  /**
   * Creates a token key.
   */
  protected function createTokenKey(string $token): void {
    Key::create([
      'id' => 'acme_feed_token',
      'label' => 'Feed token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => $token],
    ])->save();
  }

  /**
   * Creates the service account key.
   */
  protected function createServiceAccountKey(): void {
    Key::create([
      'id' => 'acme_service_account',
      'label' => 'Acme service account',
      'key_type' => 'merchant_api_credentials',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => $this->serviceAccountJson()],
    ])->save();
  }

  /**
   * Generates the feed's files in this process.
   */
  protected function generate(MerchantFeedInterface $feed): void {
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, 'generate');
  }

}

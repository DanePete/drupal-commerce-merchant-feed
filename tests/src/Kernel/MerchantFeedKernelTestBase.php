<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Feed\BuildResult;
use Drupal\commerce_merchant_feed\Feed\Issue;
use Drupal\commerce_merchant_feed_test\FakeGoogle;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\key\Entity\Key;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use Drupal\Tests\commerce_merchant_feed\Traits\ServiceAccountKeyTrait;
use Drupal\user\Entity\Role;

/**
 * Sets up a store with made-up products for merchant feed tests.
 */
abstract class MerchantFeedKernelTestBase extends CommerceKernelTestBase {

  use ServiceAccountKeyTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'file',
    'image',
    'key',
    'commerce_product',
    'commerce_merchant_feed',
    'commerce_merchant_feed_test',
  ];

  /**
   * A counter for made-up SKUs.
   */
  protected int $skuCounter = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installEntitySchema('commerce_product_variation');
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_attribute');
    $this->installEntitySchema('commerce_product_attribute_value');
    $this->installConfig(['user', 'commerce_product', 'image']);
    $this->installSchema('commerce_merchant_feed', [
      'commerce_merchant_feed_issue',
      'commerce_merchant_feed_sync',
      'commerce_merchant_feed_orphan',
      'commerce_merchant_feed_dirty',
      'commerce_merchant_feed_offer',
    ]);

    // Anonymous visitors may browse the catalog, as on a normal shop.
    Role::load(AnonymousUserSession::ANONYMOUS_ROLE)->grantPermission('view commerce_product')->save();

    $this->addField('commerce_product', 'default', 'field_brand', 'string', 'Brand');
    $this->addField('commerce_product', 'default', 'field_image', 'image', 'Images', -1);
    $this->addField('commerce_product_variation', 'default', 'field_gtin', 'string', 'GTIN');
    $this->addField('commerce_product_variation', 'default', 'field_in_stock', 'boolean', 'In stock');
    $this->addField('commerce_product_variation', 'default', 'field_stock', 'integer', 'Stock');

    // The account switcher needs a current user to switch back to.
    $this->container->get('current_user')->setAccount($this->createUser([], NULL, TRUE));
  }

  /**
   * Adds a field to a bundle.
   */
  protected function addField(string $entity_type_id, string $bundle, string $field_name, string $type, string $label, int $cardinality = 1): void {
    if (!FieldStorageConfig::loadByName($entity_type_id, $field_name)) {
      FieldStorageConfig::create([
        'entity_type' => $entity_type_id,
        'field_name' => $field_name,
        'type' => $type,
        'cardinality' => $cardinality,
      ])->save();
    }
    FieldConfig::create([
      'entity_type' => $entity_type_id,
      'bundle' => $bundle,
      'field_name' => $field_name,
      'label' => $label,
    ])->save();
  }

  /**
   * Creates an image file.
   */
  protected function createImage(string $name): FileInterface {
    $uri = 'public://' . $name . '.png';
    // A valid 1x1 PNG, so the image field can read its dimensions.
    file_put_contents($uri, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $file = File::create(['uri' => $uri, 'filename' => $name . '.png', 'status' => 1]);
    $file->save();
    return $file;
  }

  /**
   * Creates a product with variations.
   *
   * @param array<string, mixed> $product_values
   *   Product values on top of the defaults.
   * @param array<int, array<string, mixed>> $variations
   *   One value array per variation, on top of the defaults.
   */
  protected function createProduct(array $product_values = [], array $variations = [[]]): ProductInterface {
    $entities = [];
    foreach ($variations as $values) {
      $this->skuCounter++;
      $variation = ProductVariation::create($values + [
        'type' => 'default',
        'sku' => sprintf('ACME-%04d', $this->skuCounter),
        'title' => 'Acme anvil ' . $this->skuCounter,
        'price' => new Price('19.99', 'USD'),
        'field_gtin' => '',
        'status' => TRUE,
      ]);
      $variation->save();
      $entities[] = $variation;
    }
    $image = $this->createImage('anvil-' . $this->skuCounter);
    $product = Product::create($product_values + [
      'type' => 'default',
      'title' => 'Acme anvil',
      'body' => [
        'value' => '<p>A <strong>heavy</strong> anvil &amp; stand.</p><p>Made up.</p>',
        'format' => 'plain_text',
      ],
      'stores' => [$this->store],
      'variations' => $entities,
      'field_brand' => 'Acme',
      'field_image' => [['target_id' => $image->id(), 'alt' => 'Anvil']],
      'status' => TRUE,
    ]);
    $product->save();
    return $product;
  }

  /**
   * Returns the first variation of a product, reloaded.
   */
  protected function firstVariation(ProductInterface $product): ProductVariationInterface {
    $variation = ProductVariation::load($product->getVariationIds()[0]);
    assert($variation instanceof ProductVariationInterface);
    return $variation;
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
      'description' => 'Acme anvils for the US.',
      'store' => $this->store->uuid(),
      'content_language' => 'en',
      'target_country' => 'US',
      'currency_code' => 'USD',
      'site_url' => 'https://shop.example.test',
      'seller_name' => 'Acme Anvils',
      'formats' => ['google_xml', 'google_tsv', 'openai_jsonl'],
      'file_scheme' => 'public',
      'mapping' => [
        'id' => ['source' => 'computed:sku'],
        'title' => ['source' => 'variation:title'],
        'description' => ['source' => 'product:body'],
        'image_link' => ['source' => 'product:field_image'],
        'additional_image_link' => ['source' => 'product:field_image'],
        'brand' => ['source' => 'product:field_brand'],
        'gtin' => ['source' => 'variation:field_gtin'],
        'condition' => ['source' => 'static', 'value' => 'new'],
        'item_group_id' => ['source' => 'computed:product'],
      ],
      'availability' => ['plugin' => 'always_in_stock', 'configuration' => []],
      'batch_size' => 50,
      'interval' => 86400,
    ]);
    $feed->save();
    return $feed;
  }

  /**
   * Adds Merchant API settings and a service account key to a feed.
   */
  protected function enableMerchantApi(MerchantFeedInterface $feed): MerchantFeedInterface {
    if (!Key::load('acme_service_account')) {
      Key::create([
        'id' => 'acme_service_account',
        'label' => 'Acme service account',
        'key_type' => 'merchant_api_credentials',
        'key_provider' => 'config',
        'key_provider_settings' => ['key_value' => $this->serviceAccountJson()],
      ])->save();
    }
    $feed->set('merchant_api', [
      'enabled' => TRUE,
      'account_id' => '1234567',
      'data_source_id' => '7654321',
      'credentials_key' => 'acme_service_account',
    ]);
    $feed->save();
    return $feed;
  }

  /**
   * Builds one variation into an item.
   */
  protected function build(MerchantFeedInterface $feed, ProductVariationInterface $variation): BuildResult {
    $builder = $this->container->get('commerce_merchant_feed.item_builder');
    return $builder->build($variation, $builder->prepare($feed));
  }

  /**
   * Returns the issue codes of a result.
   *
   * @return string[]
   *   The codes.
   */
  protected function codes(BuildResult $result): array {
    return array_map(static fn (Issue $issue): string => $issue->code, $result->issues);
  }

  /**
   * Returns what the fake Google recorded.
   *
   * @return array<string, mixed>
   *   The data.
   */
  protected function fakeGoogle(): array {
    return FakeGoogle::data($this->container->get('state'));
  }

  /**
   * Updates the fake Google's state.
   *
   * @param array<string, mixed> $values
   *   Keys to replace.
   */
  protected function setFakeGoogle(array $values): void {
    $this->container->get('state')->set(FakeGoogle::STATE, $values + $this->fakeGoogle());
  }

}

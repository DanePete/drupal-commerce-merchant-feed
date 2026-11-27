<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Feed\AttributeRegistry;
use Drupal\commerce_merchant_feed\Feed\ValueExtractor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\Entity\Media;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reads attribute values from real field types.
 */
#[CoversClass(ValueExtractor::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class ValueExtractorTest extends MerchantFeedKernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['physical', 'link', 'media', 'datetime'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('media');
    $this->installConfig(['media']);
  }

  /**
   * Adds a field with storage settings.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string $field_name
   *   The field name.
   * @param string $type
   *   The field type.
   * @param array<string, mixed> $settings
   *   Storage settings.
   */
  protected function addConfiguredField(string $entity_type_id, string $field_name, string $type, array $settings = []): void {
    FieldStorageConfig::create([
      'entity_type' => $entity_type_id,
      'field_name' => $field_name,
      'type' => $type,
      'settings' => $settings,
    ])->save();
    FieldConfig::create([
      'entity_type' => $entity_type_id,
      'bundle' => 'default',
      'field_name' => $field_name,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Extracts the values of one variation field for an attribute.
   *
   * @return list<mixed>
   *   The values.
   */
  protected function extract(string $field_name, string $attribute, mixed $value): array {
    $product = $this->createProduct([], [[$field_name => $value]]);
    return $this->container->get('commerce_merchant_feed.value_extractor')->extract($this->firstVariation($product), $field_name, AttributeRegistry::get($attribute), 'https://shop.example.test');
  }

  /**
   * Weights convert to the units Google accepts.
   */
  public function testWeights(): void {
    $this->addConfiguredField('commerce_product_variation', 'field_weight', 'physical_measurement', [
      'measurement_type' => 'weight',
    ]);
    $this->assertSame([
      ['value' => '2.5', 'unit' => 'lb'],
    ], $this->extract('field_weight', 'shipping_weight', ['number' => '2.500000', 'unit' => 'lb']));
    $this->assertSame([
      ['value' => '1.5', 'unit' => 'g'],
    ], $this->extract('field_weight', 'shipping_weight', ['number' => '1500', 'unit' => 'mg']));
    $this->assertSame([
      ['value' => '1', 'unit' => 'g'],
    ], $this->extract('field_weight', 'shipping_weight', ['number' => '5', 'unit' => 'ct']));
  }

  /**
   * Dates are read as UTC timestamps, date-only values at midnight.
   */
  public function testDates(): void {
    $this->addConfiguredField('commerce_product_variation', 'field_available', 'datetime', [
      'datetime_type' => 'datetime',
    ]);
    $this->assertSame([
      gmmktime(9, 30, 0, 3, 1, 2027),
    ], $this->extract('field_available', 'availability_date', '2027-03-01T09:30:00'));
    $this->addConfiguredField('commerce_product_variation', 'field_release', 'datetime', ['datetime_type' => 'date']);
    $this->assertSame([
      gmmktime(0, 0, 0, 3, 1, 2027),
    ], $this->extract('field_release', 'availability_date', '2027-03-01'));
  }

  /**
   * List fields give labels to text attributes and keys to enums.
   */
  public function testListFields(): void {
    $this->addConfiguredField('commerce_product_variation', 'field_finish', 'list_string', [
      'allowed_values' => ['matte' => 'Matte black', 'gloss' => 'Gloss red'],
    ]);
    $this->assertSame(['Matte black'], $this->extract('field_finish', 'color', 'matte'));
    $this->addConfiguredField('commerce_product_variation', 'field_condition', 'list_string', [
      'allowed_values' => ['new' => 'Brand new', 'used' => 'Pre-owned'],
    ]);
    $this->assertSame(['used'], $this->extract('field_condition', 'condition', 'used'));
  }

  /**
   * Yes/no text and numbers become flags.
   */
  public function testFlags(): void {
    $this->addConfiguredField('commerce_product_variation', 'field_adult', 'string');
    $this->assertSame([TRUE], $this->extract('field_adult', 'adult', 'Yes'));
    $this->assertSame([], $this->extract('field_adult', 'adult', 'perhaps'), 'Words that are not a flag give no value.');
  }

  /**
   * Link fields and media references give image URLs.
   */
  public function testImageSources(): void {
    $this->addConfiguredField('commerce_product_variation', 'field_image_url', 'link');
    $this->assertSame([
      'https://cdn.example.test/anvil.jpg',
    ], $this->extract('field_image_url', 'image_link', ['uri' => 'https://cdn.example.test/anvil.jpg']));
    $this->assertSame([], $this->extract('field_image_url', 'image_link', [
      'uri' => 'internal:/node/1',
    ]), 'Only absolute http(s) links count.');

    $type = $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $file = $this->createImage('media-anvil');
    $source_field = $type->getSource()->getSourceFieldDefinition($type)->getName();
    $media = Media::create([
      'bundle' => 'picture',
      'name' => 'Anvil',
      $source_field => ['target_id' => $file->id(), 'alt' => 'Anvil'],
    ]);
    $media->save();
    $this->addConfiguredField('commerce_product_variation', 'field_media', 'entity_reference', [
      'target_type' => 'media',
    ]);
    $values = $this->extract('field_media', 'image_link', ['target_id' => $media->id()]);
    $this->assertCount(1, $values);
    $this->assertMatchesRegularExpression('#^https://shop\.example\.test/.*/media-anvil\.png$#', $values[0]);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Feed\ItemBuilder;
use Drupal\commerce_merchant_feed_test\EventSubscriber\TestFeedSubscriber;
use Drupal\commerce_merchant_feed_test\Hook\TestAccessHooks;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductAttribute;
use Drupal\commerce_product\Entity\ProductAttributeValue;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Builds items from real products and variations.
 */
#[CoversClass(ItemBuilder::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class ItemBuilderTest extends MerchantFeedKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['language', 'taxonomy'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['language']);
  }

  /**
   * A complete product becomes a complete item with absolute URLs.
   */
  public function testCompleteItem(): void {
    $product = $this->createProduct([], [['field_gtin' => '0 12345-67890 5', 'list_price' => new Price('24.50', 'USD')]]);
    $variation = $this->firstVariation($product);
    $result = $this->build($this->createFeed(['price' => ['use_list_price' => TRUE]]), $variation);

    $this->assertTrue($result->isIncluded(), implode(', ', $this->codes($result)));
    $item = $result->item;
    $this->assertSame('ACME-0001', $item->get('id'));
    $this->assertSame('Acme anvil', $item->get('title'), 'Commerce generates variation titles from the product.');
    $this->assertSame('A heavy anvil & stand. Made up.', $item->get('description'));
    $this->assertSame('https://shop.example.test/product/' . $product->id() . '?v=' . $variation->id(), $item->get('link'));
    $this->assertMatchesRegularExpression('#^https://shop\.example\.test/.*/anvil-1\.png$#', $item->get('image_link'));
    $this->assertSame([], $item->get('additional_image_link') ?? [], 'The main image is not repeated as an additional image.');
    $this->assertSame('Acme', $item->get('brand'));
    $this->assertSame('012345678905', $item->get('gtin'));
    $this->assertSame('new', $item->get('condition'));
    $this->assertSame('in_stock', $item->get('availability'));
    // The list price is higher, so it is the regular price and the resolved
    // price is the sale price.
    $this->assertSame('24.50 USD', $item->getPrice()->getNumber() . ' ' . $item->getPrice()->getCurrencyCode());
    $this->assertSame('19.99', $item->getSalePrice()->getNumber());
    $this->assertNull($item->get('item_group_id'), 'A single-variation product has no item group.');
  }

  /**
   * Variants share an item group and carry their attribute options.
   */
  public function testVariantsShareGroup(): void {
    $color = ProductAttribute::create(['id' => 'color', 'label' => 'Color']);
    $color->save();
    $this->container->get('commerce_product.attribute_field_manager')->createField($color, 'default');
    $red = ProductAttributeValue::create(['attribute' => 'color', 'name' => 'Red']);
    $red->save();
    $blue = ProductAttributeValue::create(['attribute' => 'color', 'name' => 'Blue']);
    $blue->save();

    $product = $this->createProduct([], [
      ['attribute_color' => $red->id()],
      ['attribute_color' => $blue->id()],
    ]);
    $feed = $this->createFeed();
    $feed->set('mapping', ['color' => ['source' => 'variation:attribute_color']] + $feed->getMapping())->save();

    $items = [];
    foreach ($product->getVariationIds() as $id) {
      $variation = ProductVariation::load($id);
      $this->assertInstanceOf(ProductVariationInterface::class, $variation);
      $result = $this->build($feed, $variation);
      $this->assertTrue($result->isIncluded());
      $items[] = $result->item;
    }
    $this->assertSame('product-' . $product->id(), $items[0]->get('item_group_id'));
    $this->assertSame($items[0]->get('item_group_id'), $items[1]->get('item_group_id'));
    $this->assertSame('Red', $items[0]->get('color'));
    $this->assertSame(['Color' => 'Blue'], $items[1]->getVariantOptions());

    // Without the variant attribute mapped, Google cannot tell them apart.
    $feed->set('mapping', array_diff_key($feed->getMapping(), ['color' => TRUE]))->save();
    $result = $this->build($feed, ProductVariation::load($product->getVariationIds()[0]));
    $this->assertContains('missing_variant_attribute', $this->codes($result));
  }

  /**
   * A shop's own products can take the store's name as their brand.
   */
  public function testStoreNameAsBrand(): void {
    $product = $this->createProduct(['field_brand' => '']);
    $feed = $this->createFeed();
    $feed->set('mapping', ['brand' => ['source' => 'computed:store_name']] + $feed->getMapping())->save();
    $result = $this->build($feed, $this->firstVariation($product));
    $this->assertTrue($result->isIncluded(), implode(', ', $this->codes($result)));
    $this->assertSame($this->store->getName(), $result->item?->get('brand'));
  }

  /**
   * A subscriber's exclusion reason is stored as an escaped argument.
   */
  public function testExclusionReasonIsAnArgument(): void {
    $product = $this->createProduct();
    \Drupal::state()->set(TestFeedSubscriber::EXCLUDE, ['ACME-0001']);
    \Drupal::state()->set(TestFeedSubscriber::EXCLUDE_REASON, 'Recalled: <script>alert(1)</script>');
    $result = $this->build($this->createFeed(), $this->firstVariation($product));
    $message = $result->issues[0]->message;
    $this->assertSame('Excluded by a module: @reason', $message->getUntranslatedString());
    $this->assertSame('Excluded by a module: Recalled: &lt;script&gt;alert(1)&lt;/script&gt;', (string) $message);
  }

  /**
   * Products an anonymous visitor cannot see or buy are left out.
   */
  public function testIneligibleProductsAreExcluded(): void {
    $feed = $this->createFeed();

    $unpublished = $this->createProduct(['status' => FALSE]);
    $this->assertSame(['unpublished'], $this->codes($this->build($feed, $this->firstVariation($unpublished))));

    $other_store = $this->createStore('Northwind', 'northwind@example.test');
    $elsewhere = $this->createProduct(['stores' => [$other_store]]);
    $this->assertSame(['not_in_store'], $this->codes($this->build($feed, $this->firstVariation($elsewhere))));

    $visible = $this->createProduct();
    Role::load(AnonymousUserSession::ANONYMOUS_ROLE)->revokePermission('view commerce_product')->save();
    $this->assertSame(['access_denied'], $this->codes($this->build($feed, $this->firstVariation($visible))));
  }

  /**
   * A variation hidden from anonymous visitors is left out.
   *
   * Access modules hide single variations (wholesale-only, members-only)
   * of products everyone may view. Google's crawler could not see such an
   * offer, and its price is not public.
   */
  public function testHiddenVariationIsExcluded(): void {
    $feed = $this->createFeed();
    $product = $this->createProduct([], [[], []]);
    [$public_id, $hidden_id] = $product->getVariationIds();
    $this->container->get('state')->set(TestAccessHooks::HIDDEN, [ProductVariation::load($hidden_id)->getSku()]);

    $public = $this->build($feed, ProductVariation::load($public_id));
    $this->assertTrue($public->isIncluded(), implode(', ', $this->codes($public)));
    $this->assertSame(['access_denied'], $this->codes($this->build($feed, ProductVariation::load($hidden_id))));
  }

  /**
   * A site in a subdirectory keeps aliases that start like the subdirectory.
   *
   * Cron and Drush without --uri generate paths without the base path. A
   * product aliased /shop/anvil on a site installed in /shop is then
   * /shop/anvil, which must still become /shop/shop/anvil, not lose a
   * segment because it looks as if the base path were already there.
   */
  public function testSubdirectoryKeepsAliasesThatStartLikeIt(): void {
    $this->enableModules(['path_alias']);
    $this->installEntitySchema('path_alias');
    $product = $this->createProduct();
    $this->container->get('entity_type.manager')->getStorage('path_alias')->create([
      'path' => '/product/' . $product->id(),
      'alias' => '/shop/anvil',
      'langcode' => 'und',
    ])->save();
    $variation = $this->firstVariation($product);
    $result = $this->build($this->createFeed(['site_url' => 'https://example.test/shop']), $variation);
    $this->assertSame('https://example.test/shop/shop/anvil?v=' . $variation->id(), $result->item?->get('link'));
  }

  /**
   * A feed in a language the product lacks leaves it out.
   */
  public function testUntranslatedProductIsExcluded(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $product = $this->createProduct();
    $feed = $this->createFeed(['id' => 'acme_fr', 'content_language' => 'fr', 'target_country' => 'FR']);
    $this->assertSame(['not_translated'], $this->codes($this->build($feed, $this->firstVariation($product))));
  }

  /**
   * Missing required values and images are errors; bad optional ones drop.
   */
  public function testValidationIssues(): void {
    $product = $this->createProduct(['field_image' => [], 'field_brand' => ''], [['field_gtin' => '012345678901']]);
    $result = $this->build($this->createFeed(), $this->firstVariation($product));
    $this->assertFalse($result->isIncluded());
    $codes = $this->codes($result);
    $this->assertContains('missing_image', $codes);
    $this->assertContains('missing_brand', $codes);
    $this->assertContains('invalid_gtin', $codes, 'A GTIN with a wrong check digit is reported.');
  }

  /**
   * Fixed values, product type labels and taxonomy paths fill attributes.
   */
  public function testComputedAndTaxonomySources(): void {
    Vocabulary::create(['vid' => 'categories', 'name' => 'Categories'])->save();
    $tools = Term::create(['vid' => 'categories', 'name' => 'Tools']);
    $tools->save();
    $anvils = Term::create(['vid' => 'categories', 'name' => 'Anvils', 'parent' => $tools->id()]);
    $anvils->save();
    $this->addField('commerce_product', 'default', 'field_category', 'entity_reference', 'Category');
    $storage = \Drupal::entityTypeManager()->getStorage('field_storage_config')->load('commerce_product.field_category');
    $storage->setSetting('target_type', 'taxonomy_term')->save();

    $product = $this->createProduct(['field_category' => $anvils->id()]);
    $feed = $this->createFeed();
    $feed->set('mapping', [
      'google_product_category' => ['source' => 'product:field_category'],
      'product_type' => ['source' => 'computed:product_bundle'],
      'custom_label_0' => ['source' => 'static', 'value' => 'Winter sale'],
      'adult' => ['source' => 'static', 'value' => 'no'],
      'shipping_label' => ['source' => 'static', 'value' => 'heavy'],
    ] + $feed->getMapping())->save();

    $item = $this->build($feed, $this->firstVariation($product))->item;
    $this->assertSame('Tools > Anvils', $item->get('google_product_category'));
    $this->assertSame('Default', $item->get('product_type'));
    $this->assertSame('Winter sale', $item->get('custom_label_0'));
    $this->assertFalse($item->get('adult'));
    $this->assertSame('heavy', $item->get('shipping_label'));
  }

  /**
   * Availability comes from the configured source plugin.
   */
  public function testAvailabilitySources(): void {
    $in = $this->firstVariation($this->createProduct([], [['field_in_stock' => TRUE, 'field_stock' => 4]]));
    $out = $this->firstVariation($this->createProduct([], [['field_in_stock' => FALSE, 'field_stock' => 0]]));

    $feed = $this->createFeed([
      'availability' => [
        'plugin' => 'field',
        'configuration' => ['field_name' => 'field_in_stock', 'value_map' => [], 'fallback' => 'out_of_stock'],
      ],
    ]);
    $this->assertSame('in_stock', $this->build($feed, $in)->item->get('availability'));
    $this->assertSame('out_of_stock', $this->build($feed, $out)->item->get('availability'));

    $feed->set('availability', [
      'plugin' => 'field',
      'configuration' => ['field_name' => 'field_stock', 'value_map' => [], 'fallback' => 'backorder'],
    ])->save();
    $this->assertSame('in_stock', $this->build($feed, $in)->item->get('availability'));
    $result = $this->build($feed, $out);
    $this->assertSame('backorder', $result->item->get('availability'));
    $this->assertContains('missing_availability_date', $this->codes($result), 'Backorders without a date are warned about.');

    $feed->set('availability', [
      'plugin' => 'field',
      'configuration' => [
        'field_name' => 'field_stock',
        'value_map' => [['value' => '0', 'availability' => 'preorder']],
        'fallback' => 'out_of_stock',
      ],
    ])->save();
    $result = $this->build($feed, $out);
    $this->assertFalse($result->isIncluded(), 'A preorder without an availability date is an error.');
    $this->assertContains('missing_availability_date', $this->codes($result));
  }

  /**
   * Handling and transit times come from the feed and from subscribers.
   */
  public function testShippingTimes(): void {
    $variation = $this->firstVariation($this->createProduct());
    $feed = $this->createFeed();
    $feed->set('shipping', [
      'handling_min' => 1,
      'handling_max' => 2,
      'transit_min' => NULL,
      'transit_max' => NULL,
      'override' => FALSE,
      'override_service' => '',
      'override_price' => '',
    ])->save();
    $item = $this->build($feed, $variation)->item;
    $this->assertSame(1, $item->get('min_handling_time'));
    $this->assertSame(2, $item->get('max_handling_time'));
    $this->assertNull($item->get('shipping'), 'No shipping rate without an override.');

    // A delivery promise module supplies per-variation times.
    \Drupal::state()->set(TestFeedSubscriber::SHIPPING, [0, 1, 3, 5]);
    $feed->set('shipping', [
      'override' => TRUE,
      'override_service' => 'Ground',
      'override_price' => '4.99',
    ] + $feed->getShippingSettings())->save();
    $item = $this->build($feed, $variation)->item;
    $this->assertSame(0, $item->get('min_handling_time'));
    $this->assertSame(1, $item->get('max_handling_time'));
    $rate = $item->get('shipping')[0];
    $this->assertSame('US', $rate['country']);
    $this->assertSame('Ground', $rate['service']);
    $this->assertSame('4.99', $rate['price']->getNumber());
    $this->assertSame(3, $rate['min_transit_time']);
    $this->assertSame(5, $rate['max_transit_time']);
  }

  /**
   * Subscribers can exclude items and add attributes, but not set prices.
   */
  public function testItemAlterEvent(): void {
    $kept = $this->firstVariation($this->createProduct());
    $dropped = $this->firstVariation($this->createProduct());
    $state = \Drupal::state();
    $state->set(TestFeedSubscriber::EXCLUDE, [$dropped->getSku()]);
    $state->set(TestFeedSubscriber::ALTER, [
      'custom_label_4' => 'from-subscriber',
      'excluded_destination' => 'Display_ads',
    ]);
    $feed = $this->createFeed();

    $this->assertSame(['excluded'], $this->codes($this->build($feed, $dropped)));
    $item = $this->build($feed, $kept)->item;
    $this->assertSame('from-subscriber', $item->get('custom_label_4'));
    $this->assertSame('Display_ads', $item->get('excluded_destination'));

    $state->set(TestFeedSubscriber::SET_PRICE, TRUE);
    $this->expectException(\LogicException::class);
    $this->build($feed, $kept);
  }

}

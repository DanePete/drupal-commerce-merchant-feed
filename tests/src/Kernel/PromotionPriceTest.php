<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Price\FeedPriceResolver;
use Drupal\commerce_promotion\Entity\Promotion;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Promotions shown on the product page reach the feed, when enabled.
 */
#[CoversClass(FeedPriceResolver::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class PromotionPriceTest extends MerchantFeedKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'entity_reference_revisions',
    'profile',
    'state_machine',
    'commerce_number_pattern',
    'commerce_order',
    'commerce_promotion',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('profile');
    $this->installEntitySchema('commerce_order');
    $this->installEntitySchema('commerce_order_item');
    $this->installEntitySchema('commerce_promotion');
    $this->installEntitySchema('commerce_promotion_coupon');
    $this->installConfig(['commerce_order', 'commerce_promotion']);
    $this->installSchema('commerce_number_pattern', ['commerce_number_pattern_sequence']);
    $this->installSchema('commerce_promotion', ['commerce_promotion_usage']);
  }

  /**
   * Creates an active promotion.
   *
   * @param string $percentage
   *   The share off, such as "0.10".
   * @param array<string, mixed> $values
   *   More promotion values.
   */
  protected function createPromotion(string $percentage, array $values = []): void {
    Promotion::create($values + [
      'name' => 'Acme sale',
      'order_types' => ['default'],
      'stores' => [$this->store->id()],
      'status' => TRUE,
      'offer' => [
        'target_plugin_id' => 'order_item_percentage_off',
        'target_plugin_configuration' => ['percentage' => $percentage],
      ],
    ])->save();
  }

  /**
   * A public promotion becomes the sale price; others never apply.
   */
  public function testPromotionIsTheSalePrice(): void {
    $this->createPromotion('0.10');
    $variation = $this->firstVariation($this->createProduct());

    // Off by default: the resolved price alone.
    $result = $this->build($this->createFeed(), $variation);
    $this->assertSame('19.99', $result->item?->getPrice()?->getNumber());
    $this->assertNull($result->item->getSalePrice());

    $feed = $this->createFeed(['id' => 'acme_promo', 'price' => ['adjustments' => ['promotion']]]);
    $result = $this->build($feed, $variation);
    $this->assertSame('19.99', $result->item?->getPrice()?->getNumber(), 'The regular price stays.');
    $this->assertSame('17.99', $result->item->getSalePrice()?->getNumber(), '10 % off, as the product page shows it.');
  }

  /**
   * A promotion limited to logged-in customers stays out of the feed.
   */
  public function testCustomerPromotionDoesNotApply(): void {
    // Only for authenticated customers: the anonymous Context never matches.
    $this->createPromotion('0.30', [
      'conditions' => [
        [
          'target_plugin_id' => 'order_customer_role',
          'target_plugin_configuration' => ['roles' => [Role::AUTHENTICATED_ID]],
        ],
      ],
    ]);
    $variation = $this->firstVariation($this->createProduct());
    $result = $this->build($this->createFeed(['price' => ['adjustments' => ['promotion']]]), $variation);
    $this->assertSame('19.99', $result->item?->getPrice()?->getNumber());
    $this->assertNull($result->item->getSalePrice());
  }

}

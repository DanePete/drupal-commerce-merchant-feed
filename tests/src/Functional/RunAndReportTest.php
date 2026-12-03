<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Functional;

use Drupal\commerce_merchant_feed\Controller\FeedReportController;
use Drupal\commerce_merchant_feed\Form\FeedRunForm;
use Drupal\commerce_merchant_feed\MerchantFeedListBuilder;
use Drupal\commerce_merchant_feed_test\FakeGoogle;
use Drupal\commerce_merchant_feed_test\EventSubscriber\TestFeedSubscriber;
use Drupal\commerce_product\Entity\Product;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs feeds from the admin UI and reads the report.
 */
#[CoversClass(FeedRunForm::class)]
#[CoversClass(FeedReportController::class)]
#[CoversClass(MerchantFeedListBuilder::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class RunAndReportTest extends MerchantFeedBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['help'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createProduct();
    $this->createProduct(['field_brand' => '', 'title' => 'Northwind sledge']);
    $this->createProduct(['field_image' => []]);
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce_merchant_feed',
      'administer commerce_product',
      'access administration pages',
    ]));
  }

  /**
   * Generation runs as a batch and the report explains what was left out.
   */
  public function testGenerateAndReport(): void {
    $this->createFeed();
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/report');
    $this->assertSession()->pageTextContains('No run has completed yet.');

    $this->drupalGet('admin/commerce/config/merchant-feeds');
    $this->clickLink('Generate now');
    $this->assertSession()->pageTextContains('Generate the Acme US feed files now?');
    $this->submitForm([], 'Generate');
    $this->assertSession()->pageTextContains('Included: 1. Left out: 2. Warnings: 3.');
    $this->assertSession()->addressEquals('admin/commerce/config/merchant-feeds/acme_us/report');

    $session = $this->assertSession();
    $session->pageTextContains('2 products left out of the feed.');
    // All three lack a GTIN, but only the one sent counts as sent.
    $session->pageTextContains('1 product sent with warnings.');
    $session->elementExists('css', 'table caption:contains("Issues")');
    $session->linkExists('Northwind sledge');
    $session->pageTextContains('missing_brand');
    $session->pageTextContains('The required attribute image_link has no value.');

    // Filter to one issue code.
    $this->clickLink('1 × missing_image (image_link, left out)');
    $session->pageTextNotContains('Northwind sledge');
    $session->pageTextContains('image_link');
    $session->linkExists('Clear the "missing_image" filter');

    // The list builder summarizes the run.
    $this->drupalGet('admin/commerce/config/merchant-feeds');
    $session->pageTextContains('1 included, 2 left out');

    // Fixing a product and validating updates the report.
    Product::load(2)->set('field_brand', 'Northwind')->save();
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/validate');
    $this->submitForm([], 'Validate');
    $session->pageTextContains('Included: 2. Left out: 1. Warnings: 3.');
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/report');
    $session->pageTextContains('1 product left out of the feed.');
    $session->pageTextContains('2 products sent with warnings.');

    // A subscriber's reason built from product data is shown, escaped.
    \Drupal::state()->set(TestFeedSubscriber::EXCLUDE, ['ACME-0001']);
    \Drupal::state()->set(TestFeedSubscriber::EXCLUDE_REASON, 'Recalled: <script>alert("x")</script>');
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/validate');
    $this->submitForm([], 'Validate');
    $session->pageTextContains('Excluded by a module: Recalled: <script>alert("x")</script>');
    $session->responseNotContains('<script>alert("x")</script>');
  }

  /**
   * A generation refused by the deletion limit can be confirmed in the UI.
   */
  public function testRefusedGenerationCanBeConfirmed(): void {
    for ($i = 0; $i < 4; $i++) {
      $this->createProduct();
    }
    $this->createFeed();
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/generate');
    $this->submitForm([], 'Generate');
    $session = $this->assertSession();
    $session->pageTextContains('Included: 5. Left out: 2.');

    // Anonymous visitors lose access to the catalog: the new files would
    // leave out all five products, so the published ones stay.
    Role::load(AnonymousUserSession::ANONYMOUS_ROLE)->revokePermission('view commerce_product')->save();
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/generate');
    $this->submitForm([], 'Generate');
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/generate');
    $session->pageTextContains('The last generation stopped: Refused to publish feed files that leave out 5 of the 5 products published last time');
    $session->pageTextContains('access_denied (7)');
    $this->assertSame(5, substr_count((string) file_get_contents('public://commerce_merchant_feed/acme_us/google.xml'), '<item>'));

    // Confirming publishes them.
    $this->submitForm(['allow_mass_delete' => TRUE], 'Generate');
    $session->pageTextContains('Included: 0.');
    $this->assertSame(0, substr_count((string) file_get_contents('public://commerce_merchant_feed/acme_us/google.xml'), '<item>'));
  }

  /**
   * Pushes and purges run against the fake Merchant API.
   */
  public function testPushAndPurge(): void {
    $this->createServiceAccountKey();
    $this->createFeed([
      'merchant_api' => [
        'enabled' => TRUE,
        'account_id' => '1234567',
        'data_source_id' => '7654321',
        'credentials_key' => 'acme_service_account',
      ],
    ]);
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/push');
    $this->submitForm([], 'Push');
    $this->assertSession()->pageTextContains('Push finished: 1 sent, 0 unchanged, 0 deleted, 0 refused by Google.');
    $data = FakeGoogle::data($this->container->get('state'));
    $this->assertSame('ACME-0001', $data['inserted'][0]['offerId']);

    // Google's verdict appears in the report.
    $this->container->get('state')->set(FakeGoogle::STATE, [
      'issues' => [
        'ACME-0001' => [['severity' => 'DISAPPROVED', 'attribute' => 'image_link', 'description' => 'Image too small']],
      ],
    ] + $data);
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/status');
    $this->submitForm([], 'Read status');
    $this->assertSession()->pageTextContains('Merchant Center status read. Matched: 1. Disapproved: 1. Limited: 0.');
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/report');
    $this->assertSession()->pageTextContains('Disapproved: 1');
    $this->assertSession()->elementExists('css', 'table caption:contains("Products Google disapproved or limited")');
    $this->assertSession()->pageTextContains('image_link: Image too small');

    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/purge');
    $this->assertSession()->pageTextContains('This deletes 1 product from the Merchant Center data source.');
    $this->submitForm([], 'Delete from Merchant Center');
    $this->assertSession()->pageTextContains('Deleted from Merchant Center: 1.');
  }

  /**
   * A run that cannot start says why.
   */
  public function testRunThatCannotStart(): void {
    $this->createFeed(['formats' => ['google_xml']]);
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/push');
    $this->submitForm([], 'Push');
    $this->assertSession()->pageTextContains('The run could not start: Merchant feed "acme_us" does not push to the Merchant API.');
  }

  /**
   * The status report and help page describe the module.
   */
  public function testStatusReportAndHelp(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce_merchant_feed',
      'administer site configuration',
      'access administration pages',
      'access help pages',
    ]));
    $this->createFeed(['site_url' => 'http://default']);
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Merchant feed: Acme US');
    $this->assertSession()->pageTextContains('No site URL is set');

    $this->drupalGet('admin/help/commerce_merchant_feed');
    $this->assertSession()->pageTextContains('Commerce Merchant Feed publishes your Drupal Commerce catalog');
    $this->assertSession()->pageTextContains('Price guard');
  }

}

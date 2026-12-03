<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\FunctionalJavascript;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Form\MerchantFeedForm;
use Drupal\commerce_store\StoreCreationTrait;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_merchant_feed\Traits\ExtensionAvailabilityTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the parts of the feed form that appear and disappear.
 */
#[CoversClass(MerchantFeedForm::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class FeedFormStatesTest extends WebDriverTestBase {

  use StoreCreationTrait;
  use ExtensionAvailabilityTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['commerce_product', 'commerce_merchant_feed'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->defaultTheme = $this->firstAvailableTheme(['claro', 'default_admin']);
    parent::setUp();
  }

  /**
   * Dependent fields show only when they apply, and the form still submits.
   */
  public function testDependentFields(): void {
    $store = $this->createStore('Acme Anvils', 'shop@example.test');
    $this->drupalLogin($this->drupalCreateUser(['administer commerce_merchant_feed', 'administer commerce_store']));
    $this->drupalGet('admin/commerce/config/merchant-feeds/add');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();

    // A fixed value field appears only for "A fixed value".
    $value = $page->findField('mapping[brand][value]');
    $this->assertFalse($value->isVisible());
    $page->selectFieldOption('mapping[brand][source]', 'static');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'mapping[brand][value]']));
    $value->setValue('Acme');

    // Availability plugin settings follow the chosen plugin.
    $field_name = $page->findField('availability[configuration][field][field_name]');
    $this->assertFalse($field_name->isVisible());
    $page->selectFieldOption('availability[plugin]', 'field');
    $this->assertNotNull($session->waitForElementVisible('named', [
      'field',
      'availability[configuration][field][field_name]',
    ]));
    $page->selectFieldOption('availability[plugin]', 'always_in_stock');
    // Wait on the condition itself: the field is hidden again.
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector(\'[name="availability[configuration][field][field_name]"]\').offsetParent === null'));
    $this->assertFalse($field_name->isVisible());

    // The deletion limit guards files too, so a feed that does not push
    // shows it as well.
    $this->assertFalse($page->findField('merchant_api[enabled]')->isChecked());
    $page->find('css', 'summary:contains("Deletion limit")')?->click();
    $limit = $page->findField('merchant_api[max_delete_percent]');
    $this->assertTrue($limit->isVisible(), 'The deletion limit is shown for a feed that only writes files.');
    $limit->setValue('20');

    // Merchant API settings appear when the push is switched on.
    $page->find('css', 'summary:contains("Merchant API")')->click();
    $account = $page->findField('merchant_api[account_id]');
    $this->assertFalse($account->isVisible());
    $page->checkField('merchant_api[enabled]');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'merchant_api[account_id]']));
    $page->uncheckField('merchant_api[enabled]');

    // The shipping override price appears with the override.
    $page->find('css', 'summary:contains("Shipping")')->click();
    $price = $page->findField('shipping[override_price]');
    $this->assertFalse($price->isVisible());
    $page->checkField('shipping[override]');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'shipping[override_price]']));
    $page->uncheckField('shipping[override]');

    $page->fillField('label', 'Acme US');
    $this->assertNotNull($session->waitForElementVisible('css', '.machine-name-value'));
    $this->assertTrue($session->waitForText('Machine name: acme_us'));
    $page->fillField('site_url', 'https://shop.example.test');
    $page->selectFieldOption('store', $store->uuid());
    $page->pressButton('Save');
    $this->assertTrue($session->waitForText('Created the Acme US merchant feed.'));
    $feed = MerchantFeed::load('acme_us');
    $this->assertNotNull($feed);
    $this->assertFalse($feed->isMerchantApiEnabled());
    $this->assertSame(20, $feed->getDeletionLimit(100), 'The limit of a file-only feed is saved.');
  }

}

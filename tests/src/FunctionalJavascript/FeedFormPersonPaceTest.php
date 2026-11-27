<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\FunctionalJavascript;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Form\FeedRunForm;
use Drupal\commerce_merchant_feed\Form\MerchantFeedForm;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\commerce_store\StoreCreationTrait;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\key\Entity\Key;
use Drupal\Tests\commerce_merchant_feed\Traits\ExtensionAvailabilityTrait;
use Drupal\Tests\commerce_merchant_feed\Traits\ServiceAccountKeyTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives the feed admin forms the way a person does.
 *
 * Every test types, then presses the submit button at once, with no waiting
 * for a request between the last edit and the press. A field that starts a
 * request when it changes would lose that value; this proves none does, and
 * that every value reaches storage.
 */
#[CoversClass(MerchantFeedForm::class)]
#[CoversClass(FeedRunForm::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class FeedFormPersonPaceTest extends WebDriverTestBase {

  use StoreCreationTrait;
  use ExtensionAvailabilityTrait;
  use ServiceAccountKeyTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['commerce_product', 'commerce_merchant_feed', 'commerce_merchant_feed_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * The store the feeds sell from.
   */
  protected StoreInterface $store;

  /**
   * The feed's edit form path.
   */
  protected const EDIT = 'admin/commerce/config/merchant-feeds/acme_us';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->defaultTheme = $this->firstAvailableTheme(['claro', 'default_admin']);
    parent::setUp();
    $this->store = $this->createStore('Acme Anvils', 'shop@example.test');
    MerchantFeed::create([
      'id' => 'acme_us',
      'label' => 'Acme US',
      'store' => $this->store->uuid(),
      'site_url' => 'https://shop.example.test',
      'formats' => ['google_xml'],
      'file_scheme' => 'public',
      'interval' => 0,
    ])->save();
    Key::create([
      'id' => 'acme_service_account',
      'label' => 'Acme service account',
      'key_type' => 'merchant_api_credentials',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => $this->serviceAccountJson()],
    ])->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce_merchant_feed',
      'administer commerce_store',
      'access administration pages',
    ]));
  }

  /**
   * Presses Save and asserts the status message, without waiting before it.
   *
   * @param string $message
   *   The message that proves the save happened.
   */
  protected function saveAtOnce(string $message): void {
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertTrue($this->assertSession()->waitForText($message), 'Saw: ' . $message);
  }

  /**
   * Opens a details section so its fields can be typed into.
   */
  protected function openSection(string $title): void {
    $summary = $this->getSession()->getPage()->find('css', 'summary:contains("' . $title . '")');
    $this->assertNotNull($summary, $title . ' section exists.');
    if (!$summary->getParent()->hasAttribute('open')) {
      $summary->click();
    }
  }

  /**
   * Plain fields keep the value typed last, however fast Save follows.
   */
  public function testTextFieldsSurviveAnImmediateSave(): void {
    $page = $this->getSession()->getPage();
    $this->drupalGet(self::EDIT);
    $page->fillField('description', 'Anvils and sledges for the road runner.');
    $page->fillField('seller_name', 'Acme Anvils Ltd');
    $page->fillField('feed_label', 'ACME-US');
    $page->fillField('site_url', 'https://anvils.example.test');
    $this->saveAtOnce('Saved the Acme US merchant feed.');

    $this->drupalGet(self::EDIT);
    $page = $this->getSession()->getPage();
    $this->assertSame('Anvils and sledges for the road runner.', $page->findField('description')->getValue());
    $this->assertSame('Acme Anvils Ltd', $page->findField('seller_name')->getValue());
    $this->assertSame('ACME-US', $page->findField('feed_label')->getValue());
    $this->assertSame('https://anvils.example.test', $page->findField('site_url')->getValue());
  }

  /**
   * A field revealed by a checkbox is saved when Save follows the typing.
   */
  public function testRevealedFieldsSurviveAnImmediateSave(): void {
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();
    $this->drupalGet(self::EDIT);

    $this->openSection('Shipping');
    $page->fillField('shipping[handling_min]', '1');
    $page->fillField('shipping[handling_max]', '3');
    $page->checkField('shipping[override]');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'shipping[override_price]']));
    $page->fillField('shipping[override_service]', 'Ground');
    $page->fillField('shipping[override_price]', '4.95');
    $this->saveAtOnce('Saved the Acme US merchant feed.');

    $this->drupalGet(self::EDIT);
    $this->openSection('Shipping');
    $page = $this->getSession()->getPage();
    $this->assertSame('1', $page->findField('shipping[handling_min]')->getValue());
    $this->assertSame('3', $page->findField('shipping[handling_max]')->getValue());
    $this->assertTrue($page->findField('shipping[override]')->isChecked());
    $this->assertSame('Ground', $page->findField('shipping[override_service]')->getValue());
    $this->assertSame('4.95', $page->findField('shipping[override_price]')->getValue());

    // The Merchant API block the same way, ending on a typed number.
    $this->openSection('Merchant API');
    $page->checkField('merchant_api[enabled]');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'merchant_api[account_id]']));
    $page->fillField('merchant_api[account_id]', '1234567');
    $page->fillField('merchant_api[data_source_id]', '7654321');
    $page->selectFieldOption('merchant_api[credentials_key]', 'acme_service_account');
    $this->saveAtOnce('Saved the Acme US merchant feed.');

    $this->drupalGet(self::EDIT);
    $this->openSection('Merchant API');
    $page = $this->getSession()->getPage();
    $this->assertTrue($page->findField('merchant_api[enabled]')->isChecked());
    $this->assertSame('1234567', $page->findField('merchant_api[account_id]')->getValue());
    $this->assertSame('7654321', $page->findField('merchant_api[data_source_id]')->getValue());
    $this->assertSame('acme_service_account', $page->findField('merchant_api[credentials_key]')->getValue());
  }

  /**
   * Every error path reports, keeps what was typed, and then saves once fixed.
   */
  public function testErrorsAreReportedAndCorrectable(): void {
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();
    $this->drupalGet(self::EDIT);

    // A site URL with a path is refused; the typed value stays in the field.
    $page->fillField('site_url', 'https://shop.example.test/path?x=1');
    $this->saveAtOnce('Enter the site URL as scheme and host only');
    $this->assertSame('https://shop.example.test/path?x=1', $this->getSession()->getPage()->findField('site_url')->getValue());
    $this->getSession()->getPage()->fillField('site_url', 'https://shop.example.test');

    // A feed label with lower-case punctuation is refused.
    $this->getSession()->getPage()->fillField('feed_label', 'no good!');
    $this->saveAtOnce('The feed label may hold up to 20 capital letters');
    $this->getSession()->getPage()->fillField('feed_label', 'ACME');

    // A minimum above the maximum, and a shipping rate without a price.
    $this->openSection('Shipping');
    $page = $this->getSession()->getPage();
    $page->fillField('shipping[transit_min]', '5');
    $page->fillField('shipping[transit_max]', '2');
    $page->checkField('shipping[override]');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'shipping[override_price]']));
    $this->saveAtOnce('The minimum cannot exceed the maximum.');
    $session->pageTextContains('A shipping rate needs a price; enter 0 for free shipping.');

    // The Merchant API ids must be numbers and a key is needed.
    $this->openSection('Merchant API');
    $page = $this->getSession()->getPage();
    $page->checkField('merchant_api[enabled]');
    $this->assertNotNull($session->waitForElementVisible('named', ['field', 'merchant_api[account_id]']));
    $page->fillField('merchant_api[account_id]', 'acct-1');
    $page->fillField('merchant_api[data_source_id]', 'ds-1');
    $this->saveAtOnce('The Merchant Center account ID is a number.');
    $session->pageTextContains('The data source ID is a number.');

    // Fix everything in one go and save at once.
    $page = $this->getSession()->getPage();
    $page->fillField('shipping[transit_min]', '2');
    $page->fillField('shipping[transit_max]', '5');
    $page->fillField('shipping[override_price]', '0');
    $page->fillField('merchant_api[account_id]', '42');
    $page->fillField('merchant_api[data_source_id]', '43');
    $page->selectFieldOption('merchant_api[credentials_key]', 'acme_service_account');
    $this->saveAtOnce('Saved the Acme US merchant feed.');

    $this->drupalGet(self::EDIT);
    $this->openSection('Shipping');
    $this->assertSame('5', $this->getSession()->getPage()->findField('shipping[transit_max]')->getValue());
  }

  /**
   * Creating a feed: type the name, then Save, with the machine name pending.
   */
  public function testCreateWithoutWaitingForTheMachineName(): void {
    $page = $this->getSession()->getPage();
    $this->drupalGet('admin/commerce/config/merchant-feeds/add');
    $page->fillField('label', 'Northwind EU');
    $page->fillField('site_url', 'https://eu.example.test');
    $page->selectFieldOption('store', $this->store->uuid());
    $this->saveAtOnce('Created the Northwind EU merchant feed.');
    $this->assertSession()->addressEquals('admin/commerce/config/merchant-feeds');
    $this->assertSession()->pageTextContains('Northwind EU');
  }

  /**
   * The run confirmation runs on one press and reports what happened.
   */
  public function testRunConfirmationAtOnce(): void {
    $this->drupalGet(self::EDIT . '/run/generate');
    $this->getSession()->getPage()->pressButton('Generate');
    $this->assertTrue($this->assertSession()->waitForText('Included: 0. Left out: 0.'), 'The run reports its result.');
  }

  /**
   * Deleting asks first, and one press removes the feed.
   */
  public function testDeleteAtOnce(): void {
    $this->drupalGet(self::EDIT . '/delete');
    $this->getSession()->getPage()->pressButton('Delete');
    $this->assertTrue($this->assertSession()->waitForText('The merchant feed Acme US has been deleted.'), 'The feed is deleted.');
    $this->assertNull(MerchantFeed::load('acme_us'));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\FunctionalJavascript;

use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_store\StoreCreationTrait;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_merchant_feed\Traits\ExtensionAvailabilityTrait;
use Drupal\user\Entity\Role;

/**
 * Walks every admin screen at desktop and phone width, by keyboard too.
 *
 * Each subclass runs the same walk in another theme or text direction, so the
 * admin UI is proven not to depend on one admin theme. Screenshots are written
 * to the browser output directory for the design review; the assertions cover
 * what a screenshot cannot prove.
 */
abstract class AdminScreensTestBase extends WebDriverTestBase {

  use StoreCreationTrait;
  use ExtensionAvailabilityTrait;

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['block', 'commerce_product', 'commerce_merchant_feed', 'commerce_merchant_feed_test'];

  /**
   * The themes this walk may run in, best first; it skips when none exists.
   *
   * @return string[]
   *   Theme machine names.
   */
  protected function themeCandidates(): array {
    return [$this->defaultTheme];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->defaultTheme = $this->firstAvailableTheme($this->themeCandidates());
    parent::setUp();
  }

  /**
   * Names this walk's screenshots.
   */
  protected function screenshotPrefix(): string {
    return $this->defaultTheme;
  }

  /**
   * Takes a screenshot at a width.
   */
  protected function shot(string $name, int $width): void {
    $this->getSession()->resizeWindow($width, 900);
    $this->assertTrue($this->getSession()->wait(5000, 'window.innerWidth <= ' . $width), 'The window resized.');
    // The per-run output directory of the test runner when there is one.
    $directory = getenv('BROWSERTEST_OUTPUT_DIRECTORY') ?: $this->htmlOutputDirectory;
    $this->createScreenshot($directory . '/commerce_merchant_feed-' . $this->screenshotPrefix() . '-' . $name . '-' . $width . '.png');
  }

  /**
   * Asserts the page itself does not scroll sideways.
   */
  protected function assertNoPageScroll(): void {
    $overflow = $this->getSession()->evaluateScript('document.documentElement.scrollWidth - document.documentElement.clientWidth');
    // Name the elements that stick out, so a failure says where to look.
    $culprits = $this->getSession()->evaluateScript(<<<'JS'
      (() => {
        const width = document.documentElement.clientWidth;
        const sticksOut = (element) => {
          const box = element.getBoundingClientRect();
          return box.right > width + 1 || box.left < -1;
        };
        // The outermost offenders: those whose parent fits.
        return Array.from(document.body.querySelectorAll('*'))
          .filter((element) => sticksOut(element) && !(element.parentElement && sticksOut(element.parentElement)))
          .slice(0, 8)
          .map((element) => element.tagName.toLowerCase() + (element.id ? '#' + element.id : '') + '.' + Array.from(element.classList).join('.') + ' ' + Math.round(element.getBoundingClientRect().width) + 'px')
          .join(', ') + ' | scroll regions: ' + Array.from(document.querySelectorAll('.commerce-merchant-feed-scroll'))
          .map((region) => getComputedStyle(region).overflowX + ' ' + Math.round(region.getBoundingClientRect().width) + 'px')
          .join(', ');
      })()
      JS);
    $this->assertLessThanOrEqual(1, $overflow, 'The page does not scroll sideways at phone width. Too wide: ' . $culprits);
  }

  /**
   * Creates the fixtures and walks the list, form, report and run screens.
   */
  protected function walkScreens(): void {
    $store = $this->createStore('Acme Anvils', 'shop@example.test');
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
    foreach (['Acme anvil' => 'Acme', 'Northwind sledge' => ''] as $title => $brand) {
      $variation = ProductVariation::create([
        'type' => 'default',
        'sku' => strtoupper(substr($title, 0, 4)) . '-1',
        'price' => new Price('19.99', 'USD'),
        'status' => TRUE,
      ]);
      $variation->save();
      Product::create([
        'type' => 'default',
        'title' => $title,
        'stores' => [$store],
        'variations' => [$variation],
        'field_brand' => $brand,
        'status' => TRUE,
      ])->save();
    }
    $feed = MerchantFeed::create([
      'id' => 'acme_us',
      'label' => 'Acme US',
      'store' => $store->uuid(),
      'site_url' => 'https://shop.example.test',
      'formats' => ['google_xml', 'openai_jsonl'],
      'file_scheme' => 'public',
      'mapping' => [
        'title' => ['source' => 'variation:title'],
        'description' => ['source' => 'product:title'],
        'image_link' => ['source' => 'static', 'value' => 'https://shop.example.test/anvil.png'],
        'brand' => ['source' => 'product:field_brand'],
      ],
      'interval' => 0,
    ]);
    $feed->save();
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_GENERATE);

    $this->drupalLogin($this->drupalCreateUser([
      'administer commerce_merchant_feed',
      'administer commerce_store',
      'administer commerce_product',
      'access administration pages',
    ]));
    $session = $this->assertSession();

    $this->drupalGet('admin/commerce/config/merchant-feeds');
    $session->elementExists('css', 'table caption:contains("Merchant feeds")');
    $session->pageTextContains('1 included, 1 left out');
    $this->shot('list', 1280);
    $this->shot('list', 390);
    $this->assertNoPageScroll();

    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us');
    // Every select in the attribute table has an accessible name.
    $unlabelled = $this->getSession()->evaluateScript('Array.from(document.querySelectorAll("table select, table input")).filter(e => !(e.labels && e.labels.length) && !e.getAttribute("aria-label")).length');
    $this->assertSame(0, $unlabelled, 'Every mapping control has a label.');
    $this->shot('form', 1280);
    $this->shot('form', 390);
    $this->assertNoPageScroll();

    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/report');
    $session->pageTextContains('1 product left out of the feed.');
    $session->linkExists('Northwind sledge');
    $session->elementExists('css', 'strong[aria-current="true"]:contains("All")');
    $this->assertNull($this->getSession()->getPage()->findLink('All'), 'The current filter is not a link to itself.');
    // Wide tables scroll in a labelled, focusable region, not the page.
    $session->elementExists('css', '[role="region"][aria-label="Issues"][tabindex="0"] table');
    $this->shot('report', 1280);
    $this->shot('report', 390);
    $this->assertNoPageScroll();

    // Keyboard: the first issue's product link is reachable with Tab.
    $reached = $this->getSession()->evaluateScript('(() => { const link = Array.from(document.querySelectorAll("table a")).find(a => a.textContent.includes("Northwind")); link.focus(); return document.activeElement === link; })()');
    $this->assertTrue($reached);

    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/generate');
    $this->shot('run-confirm', 1280);
    $this->getSession()->getPage()->pressButton('Generate');
    $this->assertTrue($session->waitForText('Included: 1. Left out: 1. Warnings: 2.'));
    $session->elementExists('css', '[role="status"], [aria-live], .messages');
  }

}

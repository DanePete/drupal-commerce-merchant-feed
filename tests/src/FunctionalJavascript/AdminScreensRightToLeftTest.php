<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\FunctionalJavascript;

use Drupal\commerce_merchant_feed\Controller\FeedReportController;
use Drupal\commerce_merchant_feed\Form\MerchantFeedForm;
use Drupal\commerce_merchant_feed\MerchantFeedListBuilder;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The admin screens on a site whose default language is written right to left.
 */
#[CoversClass(FeedReportController::class)]
#[CoversClass(MerchantFeedForm::class)]
#[CoversClass(MerchantFeedListBuilder::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class AdminScreensRightToLeftTest extends AdminScreensTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['language'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * {@inheritdoc}
   */
  protected function themeCandidates(): array {
    return ['claro', 'default_admin'];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    // Arabic answers unprefixed paths, as a site's default language does.
    $this->config('language.negotiation')
      ->set('url.prefixes.ar', '')
      ->set('url.prefixes.en', 'en')
      ->save();
    $this->rebuildContainer();
  }

  /**
   * {@inheritdoc}
   */
  protected function screenshotPrefix(): string {
    return $this->defaultTheme . '-rtl';
  }

  /**
   * The list, form, report and run screens work at both widths.
   */
  public function testScreens(): void {
    $this->drupalGet('user/login');
    $this->assertSame('rtl', $this->getSession()->evaluateScript('document.documentElement.dir'), 'The site renders right to left.');
    $this->walkScreens();
  }

}

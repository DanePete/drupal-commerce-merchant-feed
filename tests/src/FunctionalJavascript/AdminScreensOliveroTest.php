<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\FunctionalJavascript;

use Drupal\commerce_merchant_feed\Controller\FeedReportController;
use Drupal\commerce_merchant_feed\Form\MerchantFeedForm;
use Drupal\commerce_merchant_feed\MerchantFeedListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The admin screens in Olivero, a front-end theme with no admin styling.
 */
#[CoversClass(FeedReportController::class)]
#[CoversClass(MerchantFeedForm::class)]
#[CoversClass(MerchantFeedListBuilder::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class AdminScreensOliveroTest extends AdminScreensTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'olivero';

  /**
   * The list, form, report and run screens work at both widths.
   */
  public function testScreens(): void {
    $this->walkScreens();
  }

}

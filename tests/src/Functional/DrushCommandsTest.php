<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Functional;

use Drupal\commerce_merchant_feed\Drush\Commands\MerchantFeedCommands;
use Drupal\commerce_merchant_feed_test\FakeGoogle;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the Drush commands against a test site.
 */
#[CoversClass(MerchantFeedCommands::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends MerchantFeedBrowserTestBase {

  use DrushTestTrait;

  /**
   * The error output with the success block's wrapping and padding collapsed.
   *
   * Drush prints success messages as a wrapped block on stderr; a phrase can
   * break across lines at the terminal width.
   */
  private function flatErrorOutput(): string {
    return trim((string) preg_replace('/\s+/', ' ', $this->getErrorOutput()));
  }

  /**
   * Generate, validate, list, push and purge from the command line.
   */
  public function testCommands(): void {
    $this->createProduct();
    $this->createProduct(['field_brand' => '']);
    $this->createServiceAccountKey();
    $this->createFeed([
      'merchant_api' => [
        'enabled' => TRUE,
        'account_id' => '1234567',
        'data_source_id' => '7654321',
        'credentials_key' => 'acme_service_account',
      ],
    ]);

    $this->drush('commerce-merchant-feed:generate', ['acme_us']);
    $this->assertStringContainsString('generate done. 1 included, 1 left out', $this->flatErrorOutput());
    $this->assertFileExists('public://commerce_merchant_feed/acme_us/google.xml');

    // Validation fails a deploy check while products are left out.
    $this->drush('commerce-merchant-feed:validate', ['acme_us'], [], NULL, NULL, 1);
    $this->assertStringContainsString('missing_brand', $this->getOutput() . $this->getErrorOutput());
    $this->drush('commerce-merchant-feed:validate', ['acme_us'], ['fail-on' => 'none']);
    $this->assertStringContainsString('Left out: 1. Sent with warnings: 1.', $this->getOutput());

    $this->drush('commerce-merchant-feed:list', [], ['format' => 'json']);
    $list = json_decode($this->getOutput(), TRUE);
    $this->assertSame('Acme US', $list['acme_us']['label']);
    $this->assertSame('on', $list['acme_us']['api']);

    $this->drush('commerce-merchant-feed:check-connection', ['acme_us']);
    $this->assertStringContainsString('Connected to Acme API source (input: API).', $this->getOutput());

    $this->drush('commerce-merchant-feed:push', ['acme_us']);
    $this->assertStringContainsString('push done.', $this->flatErrorOutput());
    $this->assertStringContainsString('1 sent', $this->flatErrorOutput());
    $this->container->get('state')->resetCache();
    $this->assertSame('ACME-0001', FakeGoogle::data($this->container->get('state'))['inserted'][0]['offerId']);

    $this->drush('commerce-merchant-feed:google-status', ['acme_us']);
    $this->assertStringContainsString('Approved: 1. Limited: 0. Disapproved: 0. Pending: 0.', $this->getOutput());

    $this->drush('commerce-merchant-feed:register-gcp', ['acme_us', 'dev@example.test']);
    $this->assertStringContainsString('registered with account 1234567', $this->flatErrorOutput());

    $this->drush('commerce-merchant-feed:purge', ['acme_us'], ['yes' => NULL]);
    $this->assertStringContainsString('1 deleted', $this->flatErrorOutput());

    // Unknown feeds are an error.
    $this->drush('commerce-merchant-feed:generate', ['northwind'], [], NULL, NULL, 1);
  }

}

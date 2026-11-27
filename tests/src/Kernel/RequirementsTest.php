<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Kernel;

use Drupal\commerce_merchant_feed\Hook\RequirementsHooks;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\key\Entity\Key;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the status report entries.
 */
#[CoversClass(RequirementsHooks::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class RequirementsTest extends MerchantFeedKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Date formats, for the "failed on" dates.
    $this->installConfig(['system']);
  }

  /**
   * Returns the requirement of the acme_us feed, with its problems as text.
   *
   * @return array{severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, text: string}
   *   The severity and the concatenated problems.
   *
   * @phpstan-impure
   */
  protected function requirement(): array {
    $requirements = $this->container->get(RequirementsHooks::class)->runtime();
    $requirement = $requirements['commerce_merchant_feed_acme_us'];
    $text = '';
    foreach ($requirement['description']['#items'] ?? [] as $item) {
      $text .= ' ' . strip_tags((string) $item);
    }
    return ['severity' => $requirement['severity'], 'text' => $text];
  }

  /**
   * A healthy feed reports OK; problems raise the severity.
   */
  public function testSeverities(): void {
    $this->createProduct();
    $feed = $this->createFeed();
    $this->container->get('commerce_merchant_feed.runner')->runNow($feed, FeedRunner::PIPELINE_GENERATE);
    $this->assertSame(RequirementSeverity::OK, $this->requirement()['severity']);

    // An unprotected token: the file sits in public files.
    Key::create([
      'id' => 'acme_feed_token',
      'label' => 'Token',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'not-a-real-token-0123456789'],
    ])->save();
    $feed->set('access_key', 'acme_feed_token')->save();
    $requirement = $this->requirement();
    $this->assertSame(RequirementSeverity::Error, $requirement['severity']);
    $this->assertStringContainsString('public file system', $requirement['text']);

    // Missing site URL, an http one, and a non-US country without VAT.
    $feed->set('access_key', NULL)->set('site_url', 'http://default')->save();
    $this->assertStringContainsString('No site URL', $this->requirement()['text']);
    $feed->set('site_url', 'http://shop.example.test')->set('target_country', 'DE')->save();
    $requirement = $this->requirement();
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertStringContainsString('HTTPS', $requirement['text']);
    $this->assertStringContainsString('VAT', $requirement['text']);
    // Google's rules follow the target country: Germany prices in euros.
    $this->assertStringContainsString('whose currency is EUR, but its prices are in USD', $requirement['text']);

    // Canada also takes prices without tax, but in Canadian dollars.
    $feed->set('site_url', 'https://shop.example.test')->set('target_country', 'CA')->save();
    $requirement = $this->requirement();
    $this->assertStringNotContainsString('VAT', $requirement['text']);
    $this->assertStringContainsString('whose currency is CAD', $requirement['text']);
    $feed->set('target_country', 'US')->save();
    $this->assertSame(RequirementSeverity::OK, $this->requirement()['severity']);
  }

  /**
   * A failed or stale run and a broken key are reported.
   */
  public function testRunAndKeyProblems(): void {
    $feed = $this->enableMerchantApi($this->createFeed(['formats' => ['google_xml']]));
    $this->assertStringContainsString('never completed', $this->requirement()['text']);

    $runner = $this->container->get('commerce_merchant_feed.runner');
    $runner->recordFailure('acme_us', FeedRunner::PIPELINE_GENERATE, 'The disk is full.');
    $requirement = $this->requirement();
    $this->assertSame(RequirementSeverity::Error, $requirement['severity']);
    $this->assertStringContainsString('The disk is full.', $requirement['text']);

    $key = Key::load('acme_service_account');
    $key->setKeyValue('{"type": "external_account"}');
    $key->save();
    $this->assertStringContainsString('not a service account key', $this->requirement()['text']);
    $this->assertSame(RequirementSeverity::Error, $this->requirement()['severity']);
    $this->assertSame('acme_us', $feed->id());
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Functional;

use Drupal\commerce_merchant_feed\Access\FeedFileAccessCheck;
use Drupal\commerce_merchant_feed\Controller\FeedFileController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who may fetch a feed file, and how it is cached.
 */
#[CoversClass(FeedFileAccessCheck::class)]
#[CoversClass(FeedFileController::class)]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class FeedFileAccessTest extends MerchantFeedBrowserTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = ['page_cache', 'dynamic_page_cache'];

  /**
   * A made-up token.
   */
  private const TOKEN = 'acme-feed-token-6c1f0b9e2d4a7c3e';

  /**
   * A public feed is served to anyone, uncached, and kept out of indexes.
   */
  public function testPublicFeed(): void {
    $this->createProduct();
    $feed = $this->createFeed();

    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(404);
    $this->assertSession()->pageTextContains('This feed has not been generated yet.');
    $this->assertSession()->responseHeaderEquals('Cache-Control', 'no-store, private');

    $this->generate($feed);
    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderEquals('Content-Type', 'application/xml; charset=utf-8');
    $this->assertSession()->responseHeaderEquals('X-Robots-Tag', 'noindex, nofollow');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-cache');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'public');
    $this->assertSession()->responseContains('<g:id>ACME-0001</g:id>');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
    $last_modified = $this->getSession()->getResponseHeader('Last-Modified');
    $this->assertNotEmpty($last_modified);

    // A second request is still not served from the page cache.
    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));

    $this->drupalGet('merchant-feed/acme_us/google.tsv');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderEquals('Content-Type', 'text/tab-separated-values; charset=utf-8');

    // A format the feed does not publish, and an unknown file.
    $this->drupalGet('merchant-feed/acme_us/openai.jsonl');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('merchant-feed/acme_us/products.csv');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('merchant-feed/northwind/google.xml');
    $this->assertSession()->statusCodeEquals(404);

    // Conditional requests are answered without the body. Last, because the
    // test browser keeps request headers for later requests.
    $this->drupalGet('merchant-feed/acme_us/google.xml', [], ['If-Modified-Since' => $last_modified]);
    $this->assertSession()->statusCodeEquals(304);
  }

  /**
   * A token-protected feed needs the token, by query or Bearer header.
   */
  public function testTokenFeed(): void {
    $this->createProduct();
    $this->createTokenKey(self::TOKEN);
    $feed = $this->createFeed(['access_key' => 'acme_feed_token', 'file_scheme' => 'private']);
    $this->generate($feed);

    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('merchant-feed/acme_us/google.xml', ['query' => ['token' => 'wrong']]);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('merchant-feed/acme_us/google.xml', ['query' => ['token' => 'wrong']]);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'A refusal is not page-cached.');

    $this->drupalGet('merchant-feed/acme_us/google.xml', ['query' => ['token' => self::TOKEN]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Cache-Control', 'private');
    $this->assertNotEmpty($this->getSession()->getResponseHeader('Last-Modified'), 'Conditional fetches work for token feeds too.');
    $this->assertSession()->responseContains('<g:id>ACME-0001</g:id>');

    $this->drupalGet('merchant-feed/acme_us/google.xml', [], ['Authorization' => 'Bearer ' . self::TOKEN]);
    $this->assertSession()->statusCodeEquals(200);

    // The file itself is not reachable around the token.
    $this->drupalGet('system/files/commerce_merchant_feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(403);

    // An administrator previews without a token.
    $this->drupalLogin($this->drupalCreateUser(['administer commerce_merchant_feed']));
    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * The token also works as an HTTP Basic password, which stays out of URLs.
   */
  public function testBasicAuthToken(): void {
    $this->createProduct();
    $this->createTokenKey(self::TOKEN);
    $this->generate($this->createFeed(['access_key' => 'acme_feed_token', 'file_scheme' => 'private']));
    $this->drupalGet('merchant-feed/acme_us/google.xml', [], ['Authorization' => 'Basic ' . base64_encode('merchant-center:wrong')]);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('merchant-feed/acme_us/google.xml', [], ['Authorization' => 'Basic ' . base64_encode('merchant-center:' . self::TOKEN)]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('<g:id>ACME-0001</g:id>');
  }

  /**
   * Repeated wrong tokens lock the address out, even with the right one.
   */
  public function testTokenFlood(): void {
    $this->createProduct();
    $this->createTokenKey(self::TOKEN);
    $this->generate($this->createFeed(['access_key' => 'acme_feed_token', 'file_scheme' => 'private']));
    for ($i = 0; $i < FeedFileAccessCheck::FLOOD_THRESHOLD; $i++) {
      $this->drupalGet('merchant-feed/acme_us/google.xml', ['query' => ['token' => 'guess-' . $i]]);
    }
    $this->drupalGet('merchant-feed/acme_us/google.xml', ['query' => ['token' => self::TOKEN]]);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * A disabled feed is refused to visitors but admins can preview it.
   */
  public function testDisabledFeed(): void {
    $this->createProduct();
    $feed = $this->createFeed();
    $this->generate($feed);
    $feed->disable()->save();
    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));

    // Enabling it again is not hidden by a cached 403.
    $feed->enable()->save();
    $this->drupalGet('merchant-feed/acme_us/google.xml');
    $this->assertSession()->statusCodeEquals(200);
  }

}

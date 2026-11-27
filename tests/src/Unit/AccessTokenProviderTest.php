<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\MerchantApi\AccessTokenProvider;
use Drupal\commerce_merchant_feed\MerchantApi\ApiException;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\commerce_merchant_feed\Traits\ServiceAccountKeyTrait;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the service account token exchange with a mocked token endpoint.
 */
#[CoversClass(AccessTokenProvider::class)]
#[Group('commerce_merchant_feed')]
final class AccessTokenProviderTest extends UnitTestCase {

  use ServiceAccountKeyTrait;

  /**
   * The signed JWT is exchanged once and the token is reused until expiry.
   */
  public function testTokenExchangeAndCaching(): void {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
      new Response(200, [
        'Content-Type' => 'application/json',
      ], '{"access_token":"ya29.one","expires_in":3599,"token_type":"Bearer"}'),
      new Response(200, [
        'Content-Type' => 'application/json',
      ], '{"access_token":"ya29.two","expires_in":3599,"token_type":"Bearer"}'),
    ]));
    $stack->push(Middleware::history($history));
    $now = 1795564800;
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(static function () use (&$now): int {
      return $now;
    });
    $provider = new AccessTokenProvider(new Client(['handler' => $stack]), $time);
    $credentials = json_decode($this->serviceAccountJson(), TRUE);

    $this->assertSame('ya29.one', $provider->getToken($credentials));
    $this->assertSame('ya29.one', $provider->getToken($credentials), 'Reused while valid.');
    $this->assertCount(1, $history);

    $request = $history[0]['request'];
    $this->assertSame('https://oauth2.googleapis.com/token', (string) $request->getUri());
    parse_str((string) $request->getBody(), $form);
    $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
    [$header, $claims, $signature] = explode('.', $form['assertion']);
    $header = json_decode(base64_decode(strtr($header, '-_', '+/')), TRUE);
    $claims = json_decode(base64_decode(strtr($claims, '-_', '+/')), TRUE);
    $this->assertSame('RS256', $header['alg']);
    $this->assertSame('feeds@acme-feeds.iam.gserviceaccount.example.test', $claims['iss']);
    $this->assertSame(AccessTokenProvider::SCOPE, $claims['scope']);
    $this->assertSame('https://oauth2.googleapis.com/token', $claims['aud']);
    $this->assertNotSame('', $signature);

    // Within a minute of expiry a new token is fetched.
    $now += 3550;
    $this->assertSame('ya29.two', $provider->getToken($credentials));
    $this->assertCount(2, $history);
  }

  /**
   * A refused key raises an exception that does not repeat the key.
   */
  public function testRefusedKey(): void {
    $stack = HandlerStack::create(new MockHandler([
      new Response(400, [], '{"error":"invalid_grant","error_description":"Invalid JWT Signature."}'),
    ]));
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(1795564800);
    $provider = new AccessTokenProvider(new Client(['handler' => $stack]), $time);
    $credentials = json_decode($this->serviceAccountJson(), TRUE);
    try {
      $provider->getToken($credentials);
      $this->fail('The key should be refused.');
    }
    catch (ApiException $e) {
      $this->assertSame(400, $e->status);
      $this->assertFalse($e->retryable);
      $this->assertStringNotContainsString('PRIVATE KEY', $e->getMessage());
      $this->assertStringNotContainsString('acme-key-1', $e->getMessage());
    }
  }

}

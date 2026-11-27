<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\MerchantApi\AccessTokenProvider;
use Drupal\commerce_merchant_feed\MerchantApi\ApiException;
use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\MerchantApi\Pause;
use Drupal\commerce_merchant_feed\MerchantApi\RetryPolicy;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

/**
 * Tests the Merchant API client against mocked HTTP responses.
 */
#[CoversClass(MerchantApiClient::class)]
#[Group('commerce_merchant_feed')]
final class MerchantApiClientTest extends UnitTestCase {

  /**
   * Requests sent.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface}>
   */
  protected array $history = [];

  /**
   * Waits requested.
   *
   * @var float[]
   */
  protected array $waits = [];

  /**
   * How many tokens were fetched.
   */
  protected int $tokens = 0;

  /**
   * Builds a client answering with the given responses.
   *
   * @param array<int, \Psr\Http\Message\ResponseInterface|\Throwable|callable> $responses
   *   The responses, or callables building one from the request.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\RetryPolicy|null $policy
   *   The retry policy; by default one without jitter.
   */
  protected function client(array $responses, ?RetryPolicy $policy = NULL): MerchantApiClient {
    $stack = HandlerStack::create(new MockHandler($responses));
    $this->history = [];
    $stack->push(Middleware::history($this->history));
    $tokens = $this->createStub(AccessTokenProvider::class);
    $tokens->method('getToken')->willReturnCallback(function (): string {
      $this->tokens++;
      return 'ya29.token-' . $this->tokens;
    });
    $tokens->method('reset')->willReturnCallback(function (): void {});
    $pause = $this->createStub(Pause::class);
    $pause->method('wait')->willReturnCallback(function (float $seconds): void {
      $this->waits[] = $seconds;
    });
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(1795564800);
    return new MerchantApiClient(new Client([
      'handler' => $stack,
    ]), $tokens, $policy ?? new RetryPolicy(random: static fn (): float => 0.0), $pause, $time, new NullLogger());
  }

  /**
   * Returns a callable answering a batch request part by part.
   *
   * @param array<string, int> $statuses
   *   Status per Content-ID; missing IDs get 200.
   * @param array<string, string> $headers
   *   Extra headers for the outer response.
   */
  protected function batchAnswer(array $statuses = [], array $headers = []): callable {
    return static function (RequestInterface $request) use ($statuses, $headers): Response {
      preg_match('/boundary=(\S+)/', $request->getHeaderLine('Content-Type'), $m);
      preg_match_all('/Content-ID: <([^>]+)>/', (string) $request->getBody(), $ids);
      $body = '';
      foreach ($ids[1] as $id) {
        $status = $statuses[$id] ?? 200;
        $json = $status === 200 ? '{"name":"ok"}' : '{"error":{"code":' . $status . ',"message":"Error for ' . $id . '"}}';
        $body .= '--' . $m[1] . "\r\nContent-Type: application/http\r\nContent-ID: <response-" . $id . ">\r\n\r\nHTTP/1.1 " . $status . " X\r\nContent-Type: application/json\r\n\r\n" . $json . "\r\n";
      }
      return new Response(200, [
        'Content-Type' => 'multipart/mixed; boundary=' . $m[1],
      ] + $headers, $body . '--' . $m[1] . '--');
    };
  }

  /**
   * Resource names use the encoded form Google recommends.
   */
  public function testProductInputName(): void {
    // The example from the productInputs reference: en~US~sku/123.
    $this->assertSame('accounts/1/productInputs/ZW5-VVN-c2t1LzEyMw', MerchantApiClient::productInputName('1', 'en', 'US', 'sku/123'));
    $this->assertSame('123', MerchantApiClient::accountFromDataSource('accounts/123/dataSources/456'));
    $this->expectException(ApiException::class);
    MerchantApiClient::accountFromDataSource('https://evil.example.test/dataSources/1');
  }

  /**
   * Inserts go to the batch endpoint with the caller's keys preserved.
   */
  public function testInsertBatch(): void {
    $client = $this->client([$this->batchAnswer(['c1' => 400])]);
    $results = $client->insertProductInputs(['client_email' => 'x'], 'accounts/123/dataSources/456', [
      11 => ['offerId' => 'A'],
      12 => ['offerId' => 'B'],
    ]);
    $this->assertTrue($results[11]->isSuccess());
    $this->assertSame(400, $results[12]->status);
    $this->assertFalse($results[12]->isRetryable());
    $this->assertSame('Error for c1', $results[12]->error);

    $request = $this->history[0]['request'];
    $this->assertSame('https://merchantapi.googleapis.com/batch/products/v1', (string) $request->getUri());
    $this->assertSame('Bearer ya29.token-1', $request->getHeaderLine('Authorization'));
    $this->assertStringContainsString('POST /products/v1/accounts/123/productInputs:insert?dataSource=' . rawurlencode('accounts/123/dataSources/456'), (string) $request->getBody());
    $this->assertSame([], $this->waits);
  }

  /**
   * Only the throttled parts are retried, after a backoff.
   */
  public function testPartialRetry(): void {
    $client = $this->client([$this->batchAnswer(['c1' => 429]), $this->batchAnswer()]);
    $results = $client->insertProductInputs([], 'accounts/1/dataSources/2', [
      'a' => ['offerId' => 'A'],
      'b' => ['offerId' => 'B'],
    ]);
    $this->assertTrue($results['a']->isSuccess());
    $this->assertTrue($results['b']->isSuccess());
    $this->assertCount(2, $this->history);
    $this->assertStringNotContainsString('"A"', (string) $this->history[1]['request']->getBody(), 'The retry sends only the failed call.');
    $this->assertSame([0.5], $this->waits);
  }

  /**
   * Whole-batch 503s and connection failures back off exponentially.
   */
  public function testWholeBatchBackoff(): void {
    $request = new Request('POST', 'https://merchantapi.googleapis.com/batch/products/v1');
    $client = $this->client([
      new Response(503, ['Retry-After' => '3'], '{"error":{"message":"Unavailable"}}'),
      new ConnectException('Timed out', $request),
      new Response(500),
      $this->batchAnswer(),
    ]);
    $results = $client->insertProductInputs([], 'accounts/1/dataSources/2', ['a' => ['offerId' => 'A']]);
    $this->assertTrue($results['a']->isSuccess());
    $this->assertSame([3.0, 1.0, 2.0], $this->waits, 'Retry-After first, then 1 s and 2 s.');
  }

  /**
   * When the retry budget runs out, a retryable result comes back.
   */
  public function testRetryBudget(): void {
    $client = $this->client(array_fill(0, 10, new Response(429, [], '{"error":{"message":"Quota exceeded"}}')), new RetryPolicy(maxAttempts: 3, random: static fn (): float => 0.0));
    $results = $client->insertProductInputs([], 'accounts/1/dataSources/2', ['a' => ['offerId' => 'A']]);
    $this->assertTrue($results['a']->isRetryable());
    $this->assertSame('Quota exceeded', $results['a']->error);
    $this->assertCount(3, $this->history);
  }

  /**
   * A wait longer than the budget is not shortened: the run hands back.
   */
  public function testLongRetryAfterHandsBack(): void {
    $client = $this->client([
      new Response(429, ['Retry-After' => '3600'], '{"error":{"message":"Slow down"}}'),
      $this->batchAnswer(),
    ]);
    $results = $client->insertProductInputs([], 'accounts/1/dataSources/2', ['a' => ['offerId' => 'A']]);
    $this->assertTrue($results['a']->isRetryable());
    $this->assertSame(3600, $results['a']->retryAfter, "Google's own delay is passed on.");
    $this->assertSame([], $this->waits, 'No in-process wait.');
    $this->assertCount(1, $this->history);
  }

  /**
   * A daily quota is retried after it resets at 12:00 UTC, not every minute.
   */
  public function testDailyQuotaWaitsForTheReset(): void {
    $client = $this->client([
      new Response(429, [], '{"error":{"code":429,"status":"RESOURCE_EXHAUSTED","message":"Quota exceeded for quota metric \'Product inputs\' and limit \'Requests per day\'."}}'),
    ]);
    $results = $client->insertProductInputs([], 'accounts/1/dataSources/2', ['a' => ['offerId' => 'A']]);
    // The mocked clock reads 2026-11-25 00:00 UTC: twelve hours to the reset.
    $this->assertSame(12 * 3600, $results['a']->retryAfter);
    $this->assertSame([], $this->waits);
  }

  /**
   * A 401 refreshes the token once; a 403 is a configuration error.
   */
  public function testAuthenticationErrors(): void {
    $client = $this->client([new Response(401), $this->batchAnswer()]);
    $results = $client->insertProductInputs([], 'accounts/1/dataSources/2', ['a' => ['offerId' => 'A']]);
    $this->assertTrue($results['a']->isSuccess());
    $this->assertSame('Bearer ya29.token-2', $this->history[1]['request']->getHeaderLine('Authorization'));

    $client = $this->client([new Response(403, [], '{"error":{"message":"The caller does not have permission"}}')]);
    $this->expectException(ApiException::class);
    $this->expectExceptionMessage('The caller does not have permission');
    $client->insertProductInputs([], 'accounts/1/dataSources/2', ['a' => ['offerId' => 'A']]);
  }

  /**
   * Deleting a product that is already gone counts as success.
   */
  public function testDelete(): void {
    $client = $this->client([$this->batchAnswer(['c0' => 404])]);
    $results = $client->deleteProductInputs([], [
      5 => ['name' => 'accounts/1/productInputs/ZW5-VVN-QQ', 'data_source' => 'accounts/1/dataSources/2'],
    ]);
    $this->assertTrue($results[5]->isSuccess());
    $this->assertStringContainsString('DELETE /products/v1/accounts/1/productInputs/ZW5-VVN-QQ?dataSource=' . rawurlencode('accounts/1/dataSources/2'), (string) $this->history[0]['request']->getBody());

    $this->expectException(ApiException::class);
    $client->deleteProductInputs([], [1 => ['name' => '../../admin', 'data_source' => 'accounts/1/dataSources/2']]);
  }

  /**
   * Direct calls read the data source and register the project.
   */
  public function testDirectCalls(): void {
    $client = $this->client([
      new Response(200, [], '{"displayName":"Acme","input":"API"}'),
      new Response(503),
      new Response(200, [], '{"gcpIds":["1"]}'),
    ]);
    $this->assertSame('Acme', $client->getDataSource([], 'accounts/1/dataSources/2')['displayName']);
    $this->assertSame('https://merchantapi.googleapis.com/datasources/v1/accounts/1/dataSources/2', (string) $this->history[0]['request']->getUri());
    $this->assertSame(['1'], $client->registerGcp([], '1', 'dev@example.test')['gcpIds']);
    $this->assertSame('{"developerEmail":"dev@example.test"}', (string) $this->history[2]['request']->getBody());
    $this->assertSame('https://merchantapi.googleapis.com/accounts/v1/accounts/1/developerRegistration:registerGcp', (string) $this->history[2]['request']->getUri());
  }

}

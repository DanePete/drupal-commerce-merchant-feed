<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Unit;

use Drupal\commerce_merchant_feed\MerchantApi\MultipartBatch;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the batch request format from Google's batch guide.
 *
 * @see https://developers.google.com/merchant/api/guides/batch-requests
 */
#[CoversClass(MultipartBatch::class)]
#[Group('commerce_merchant_feed')]
final class MultipartBatchTest extends UnitTestCase {

  /**
   * Each call becomes an application/http part with a Content-ID.
   */
  public function testBuild(): void {
    $body = MultipartBatch::build([
      'c0' => [
        'method' => 'POST',
        'path' => '/products/v1/accounts/1/productInputs:insert?dataSource=x',
        'body' => ['offerId' => 'A/1'],
      ],
      'c1' => ['method' => 'DELETE', 'path' => '/products/v1/accounts/1/productInputs/abc?dataSource=x'],
    ], 'batch_test');
    $expected = "--batch_test\r\nContent-Type: application/http\r\nContent-ID: <c0>\r\n\r\n"
      . "POST /products/v1/accounts/1/productInputs:insert?dataSource=x\r\nContent-Type: application/json\r\n\r\n"
      . '{"offerId":"A/1"}' . "\r\n"
      . "--batch_test\r\nContent-Type: application/http\r\nContent-ID: <c1>\r\n\r\n"
      . "DELETE /products/v1/accounts/1/productInputs/abc?dataSource=x\r\n\r\n"
      . "--batch_test--\r\n";
    $this->assertSame($expected, $body);
  }

  /**
   * Unsafe Content-IDs are refused.
   */
  public function testUnsafeContentId(): void {
    $this->expectException(\InvalidArgumentException::class);
    MultipartBatch::build(["c0>\r\nX-Evil: 1" => ['method' => 'GET', 'path' => '/']], 'b');
  }

  /**
   * Responses are matched by Content-ID whatever their order.
   */
  public function testParse(): void {
    $body = "preamble\r\n--batch_xyz\r\nContent-Type: application/http\r\nContent-ID: <response-c1>\r\n\r\n"
      . "HTTP/1.1 429 Too Many Requests\r\nContent-Type: application/json\r\n\r\n"
      . '{"error":{"code":429,"message":"Quota","details":[{"@type":"type.googleapis.com/google.rpc.RetryInfo","retryDelay":"30s"}]}}' . "\r\n"
      . "--batch_xyz\r\nContent-Type: application/http\r\nContent-ID: <response-c0>\r\n\r\n"
      . "HTTP/1.1 200 OK\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
      . '{"name":"accounts/1/productInputs/en~US~A"}' . "\r\n"
      . "--batch_xyz--\r\n";
    $parts = MultipartBatch::parse('multipart/mixed; boundary=batch_xyz', $body);
    $this->assertSame(['c1', 'c0'], array_keys($parts));
    $this->assertSame(200, $parts['c0']->getStatusCode());
    $this->assertSame(['name' => 'accounts/1/productInputs/en~US~A'], MultipartBatch::json($parts['c0']));
    $this->assertSame(429, $parts['c1']->getStatusCode());
  }

  /**
   * Quoted boundaries, bare line feeds and empty bodies parse too.
   */
  public function testParseVariants(): void {
    $body = "--b1\nContent-Type: application/http\nContent-ID: <response-c0>\n\nHTTP/1.1 200 OK\n\n{}\n--b1\nContent-ID: <response-c1>\n\nHTTP/1.1 204 No Content\n--b1--";
    $parts = MultipartBatch::parse('multipart/mixed; boundary="b1"', $body);
    $this->assertSame(200, $parts['c0']->getStatusCode());
    $this->assertSame(204, $parts['c1']->getStatusCode());
  }

  /**
   * A response that is not multipart is refused.
   */
  public function testNotMultipart(): void {
    $this->expectException(\UnexpectedValueException::class);
    MultipartBatch::parse('application/json', '{}');
  }

}

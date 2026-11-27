<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

use GuzzleHttp\Psr7\Message;
use Psr\Http\Message\ResponseInterface;

/**
 * Builds and parses Google's multipart/mixed batch requests.
 *
 * One HTTP request carries many API calls; each part is an
 * "application/http" message with a Content-ID that the matching response
 * part echoes as "response-<id>". Responses may come back in any order.
 *
 * @see https://developers.google.com/merchant/api/guides/batch-requests
 */
final class MultipartBatch {

  /**
   * Builds a batch body.
   *
   * @param array<string, array{method: string, path: string, body?: array<string, mixed>|null}> $calls
   *   Calls keyed by Content-ID; IDs must be header-safe ([A-Za-z0-9._-]).
   * @param string $boundary
   *   The multipart boundary.
   *
   * @return string
   *   The request body.
   */
  public static function build(array $calls, string $boundary): string {
    $body = '';
    foreach ($calls as $id => $call) {
      if (!preg_match('/^[A-Za-z0-9._-]+$/', (string) $id)) {
        throw new \InvalidArgumentException('Batch content IDs may contain only letters, digits, dots, dashes and underscores.');
      }
      $body .= '--' . $boundary . "\r\n"
        . "Content-Type: application/http\r\n"
        . 'Content-ID: <' . $id . ">\r\n\r\n"
        . $call['method'] . ' ' . $call['path'] . "\r\n";
      if (isset($call['body'])) {
        $json = json_encode($call['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $body .= "Content-Type: application/json\r\n\r\n" . $json . "\r\n";
      }
      else {
        $body .= "\r\n";
      }
    }
    return $body . '--' . $boundary . "--\r\n";
  }

  /**
   * Parses a batch response into nested responses keyed by Content-ID.
   *
   * The "response-" prefix Google adds is removed, so keys match the IDs
   * passed to build().
   *
   * @param string $content_type
   *   The outer Content-Type header, carrying the boundary.
   * @param string $body
   *   The outer response body.
   *
   * @return array<string, \Psr\Http\Message\ResponseInterface>
   *   The nested responses.
   *
   * @throws \UnexpectedValueException
   *   When the response is not a multipart batch.
   */
  public static function parse(string $content_type, string $body): array {
    if (!preg_match('/^multipart\/mixed\s*;.*boundary="?([^";]+)"?/i', $content_type, $matches)) {
      throw new \UnexpectedValueException('The batch response is not multipart/mixed.');
    }
    $boundary = $matches[1];
    $responses = [];
    $parts = explode('--' . $boundary, $body);
    // The first piece is the preamble, the last follows the closing "--".
    foreach (array_slice($parts, 1) as $part) {
      if (str_starts_with($part, '--')) {
        break;
      }
      $split = preg_split("/\r?\n\r?\n/", ltrim($part, "\r\n"), 2);
      if ($split === FALSE || count($split) !== 2) {
        continue;
      }
      [$headers, $message] = $split;
      if (!preg_match('/^Content-ID:\s*<?([^>\r\n]+)>?\s*$/mi', $headers, $id_match)) {
        continue;
      }
      $id = preg_replace('/^response-/', '', trim($id_match[1]));
      $message = rtrim($message, "\r\n");
      if (!preg_match("/\r?\n\r?\n/", $message)) {
        $message .= "\r\n\r\n";
      }
      try {
        $responses[$id] = Message::parseResponse($message);
      }
      catch (\InvalidArgumentException) {
        // An unreadable part counts as missing; the caller retries it.
        continue;
      }
    }
    return $responses;
  }

  /**
   * Decodes a JSON response body, returning an empty array for none.
   *
   * @return array<string, mixed>
   *   The decoded body.
   */
  public static function json(ResponseInterface $response): array {
    $decoded = json_decode((string) $response->getBody(), TRUE);
    return is_array($decoded) ? $decoded : [];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test;

use Drupal\Core\State\StateInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A local stand-in for Google's OAuth and Merchant API endpoints.
 *
 * Tests never reach the network: this Guzzle handler answers every request,
 * records it in state (so functional tests can inspect what the site sent),
 * and can be told to fail chosen calls.
 *
 * State (key self::STATE) holds:
 * - queue: responses ({status, headers, body}) returned first, in order.
 * - fail: offer IDs or product input names mapped to {status, times}; batch
 *   parts for them fail with that status the given number of times.
 * - requests, inserted, deleted: what was received.
 * - deleted_from: each deletion as "name dataSource", for tests that care
 *   which data source a product input was deleted from.
 * - expires: offer IDs mapped to googleExpirationDate strings.
 * - gone: offer IDs Merchant Center no longer lists (expired there).
 */
final class FakeGoogle {

  /**
   * The state key.
   */
  public const STATE = 'commerce_merchant_feed_test.fake_google';

  /**
   * Constructs the fake.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(protected StateInterface $state) {}

  /**
   * Builds a Guzzle client that talks only to this fake.
   */
  public static function client(FakeGoogle $fake): Client {
    return new Client(['handler' => HandlerStack::create($fake), 'timeout' => 5]);
  }

  /**
   * Returns the recorded data.
   *
   * @return array<string, mixed>
   *   The data.
   */
  public static function data(StateInterface $state): array {
    return $state->get(self::STATE, []) + [
      'queue' => [],
      'fail' => [],
      'requests' => [],
      'inserted' => [],
      'deleted' => [],
      'deleted_from' => [],
    ];
  }

  /**
   * Answers a request.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   * @param array<string, mixed> $options
   *   The request options.
   */
  public function __invoke(RequestInterface $request, array $options): PromiseInterface {
    $data = self::data($this->state);
    $data['requests'][] = [
      'method' => $request->getMethod(),
      'uri' => (string) $request->getUri(),
      'authorization' => $request->getHeaderLine('Authorization'),
      'content_type' => $request->getHeaderLine('Content-Type'),
      'body' => (string) $request->getBody(),
    ];
    $uri = $request->getUri();
    if ($data['queue']) {
      $next = array_shift($data['queue']);
      $response = new Response((int) $next['status'], $next['headers'] ?? [], $next['body'] ?? '');
    }
    elseif ($uri->getHost() === 'oauth2.googleapis.com') {
      $response = $this->json(200, [
        'access_token' => 'ya29.fake-token',
        'expires_in' => 3599,
        'token_type' => 'Bearer',
      ]);
    }
    elseif ($uri->getHost() === 'merchantapi.googleapis.com' && $uri->getPath() === '/batch/products/v1') {
      $response = $this->batch($request, $data);
    }
    elseif ($uri->getHost() === 'merchantapi.googleapis.com' && str_starts_with($uri->getPath(), '/datasources/v1/')) {
      $response = $this->json(200, [
        'name' => substr($uri->getPath(), strlen('/datasources/v1/')),
        'displayName' => 'Acme API source',
        'input' => 'API',
        'primaryProductDataSource' => ['feedLabel' => 'US', 'contentLanguage' => 'en'],
      ]);
    }
    elseif ($uri->getHost() === 'merchantapi.googleapis.com' && preg_match('#^/products/v1/accounts/(\d+)/products$#', $uri->getPath(), $account)) {
      $response = $this->products($request, $data, $account[1]);
    }
    elseif ($uri->getHost() === 'merchantapi.googleapis.com' && str_ends_with($uri->getPath(), ':registerGcp')) {
      $response = $this->json(200, ['name' => 'developerRegistration', 'gcpIds' => ['123']]);
    }
    else {
      $response = $this->json(404, ['error' => ['code' => 404, 'message' => 'Not found by the fake.']]);
    }
    $this->state->set(self::STATE, $data);
    return Create::promiseFor($response);
  }

  /**
   * Answers a multipart batch, part by part.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   * @param array<string, mixed> $data
   *   The recorded data, updated in place.
   */
  private function batch(RequestInterface $request, array &$data): Response {
    if (!preg_match('/boundary=([^;]+)/', $request->getHeaderLine('Content-Type'), $matches)) {
      return $this->json(400, ['error' => ['message' => 'No boundary.']]);
    }
    $boundary = trim($matches[1]);
    $out = '';
    foreach (array_slice(explode('--' . $boundary, (string) $request->getBody()), 1) as $part) {
      if (str_starts_with($part, '--')) {
        break;
      }
      preg_match('/Content-ID: <([^>]+)>/', $part, $id);
      [, $inner] = preg_split("/\r\n\r\n/", ltrim($part, "\r\n"), 2) + [1 => ''];
      [$head, $body] = preg_split("/\r\n\r\n/", $inner, 2) + [1 => ''];
      $request_line = strtok($head, "\r\n");
      [$method, $target] = explode(' ', (string) $request_line, 2) + [1 => ''];
      $json = json_decode(trim($body), TRUE) ?: [];
      $key = $method === 'POST' ? (string) ($json['offerId'] ?? '') : (string) parse_url($target, PHP_URL_PATH);
      $status = 200;
      if (isset($data['fail'][$key]) && $data['fail'][$key]['times'] > 0) {
        $status = (int) $data['fail'][$key]['status'];
        $data['fail'][$key]['times']--;
      }
      if ($status === 200) {
        if ($method === 'POST') {
          $data['inserted'][] = $json;
          $answer = $json + ['name' => 'accounts/1/productInputs/' . $key];
        }
        else {
          $data['deleted'][] = substr($key, strlen('/products/v1/'));
          parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
          $data['deleted_from'][] = substr($key, strlen('/products/v1/')) . ' ' . ($query['dataSource'] ?? '');
          $answer = [];
        }
      }
      else {
        $answer = [
          'error' => [
            'code' => $status,
            'message' => 'Fake failure for ' . $key . '.',
            'status' => $status === 429 ? 'RESOURCE_EXHAUSTED' : 'INVALID_ARGUMENT',
          ],
        ];
      }
      $out .= '--' . $boundary . "\r\nContent-Type: application/http\r\nContent-ID: <response-" . ($id[1] ?? '') . ">\r\n\r\n"
        . 'HTTP/1.1 ' . $status . ' ' . ($status === 200 ? 'OK' : 'Error') . "\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
        . json_encode($answer) . "\r\n";
    }
    $out .= '--' . $boundary . "--\r\n";
    return new Response(200, ['Content-Type' => 'multipart/mixed; boundary=' . $boundary], $out);
  }

  /**
   * Lists the products received, with the issues state assigns to them.
   *
   * State "issues" maps offer IDs to ItemLevelIssue arrays; every product is
   * approved in the US unless an issue disapproves it.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   * @param array<string, mixed> $data
   *   The recorded data.
   * @param string $account
   *   The account ID.
   */
  private function products(RequestInterface $request, array $data, string $account): Response {
    parse_str($request->getUri()->getQuery(), $query);
    $size = (int) ($data['page_size'] ?? $query['pageSize'] ?? 25);
    $offset = (int) ($query['pageToken'] ?? 0);
    $products = [];
    foreach ($data['inserted'] as $input) {
      $products[$input['offerId']] = $input;
    }
    foreach ((array) ($data['gone'] ?? []) as $offer_id) {
      unset($products[$offer_id]);
    }
    $products = array_values($products);
    $page = [];
    foreach (array_slice($products, $offset, $size) as $input) {
      $issues = $data['issues'][$input['offerId']] ?? [];
      $page[] = [
        'name' => 'accounts/' . $account . '/products/' . $input['contentLanguage'] . '~' . $input['feedLabel'] . '~' . $input['offerId'],
        'offerId' => $input['offerId'],
        'contentLanguage' => $input['contentLanguage'],
        'feedLabel' => $input['feedLabel'],
        'dataSource' => $data['data_source'] ?? 'accounts/' . $account . '/dataSources/7654321',
        'productStatus' => [
          'destinationStatuses' => [
            [
              'reportingContext' => 'SHOPPING_ADS',
              'approvedCountries' => $issues ? [] : ['US'],
              'disapprovedCountries' => $issues ? ['US'] : [],
            ],
          ],
          'itemLevelIssues' => $issues,
        ] + (isset($data['expires'][$input['offerId']]) ? ['googleExpirationDate' => $data['expires'][$input['offerId']]] : []),
      ];
    }
    $body = ['products' => $page];
    if ($offset + $size < count($products)) {
      $body['nextPageToken'] = (string) ($offset + $size);
    }
    return $this->json(200, $body);
  }

  /**
   * Builds a JSON response.
   *
   * @param int $status
   *   The status.
   * @param array<string, mixed> $body
   *   The body.
   */
  private function json(int $status, array $body): Response {
    return new Response($status, ['Content-Type' => 'application/json; charset=UTF-8'], (string) json_encode($body));
  }

}

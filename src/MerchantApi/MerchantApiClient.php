<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * A small client for the Merchant API v1 calls this module makes.
 *
 * Every URL is built from a fixed Google host and IDs validated as digits or
 * base64url, so nothing taken from configuration can point a request
 * elsewhere. Writes go through Google's batch endpoint; calls that fail with
 * 429 or a server error are retried with exponential backoff and jitter.
 *
 * @see https://developers.google.com/merchant/api/reference/rest
 */
class MerchantApiClient {

  /**
   * The Merchant API host.
   */
  public const BASE_URL = 'https://merchantapi.googleapis.com';

  /**
   * The products sub-API batch path.
   */
  public const PRODUCTS_BATCH_PATH = '/batch/products/v1';

  /**
   * Google recommends at most 100 calls per batch request.
   */
  public const MAX_BATCH = 100;

  /**
   * Constructs the client.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\AccessTokenProvider $tokenProvider
   *   The access token provider.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\RetryPolicy $retryPolicy
   *   The retry policy.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\Pause $pause
   *   Waits between retries.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger.
   */
  public function __construct(
    protected ClientInterface $httpClient,
    protected AccessTokenProvider $tokenProvider,
    protected RetryPolicy $retryPolicy,
    protected Pause $pause,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Returns the productInput resource name for an offer.
   *
   * Uses the encoded form Google recommends for every ID: base64url, without
   * padding, of "contentLanguage~feedLabel~offerId", which stays valid when
   * the offer ID contains "/", "%" or "~".
   */
  public static function productInputName(string $account_id, string $content_language, string $feed_label, string $offer_id): string {
    $encoded = rtrim(strtr(base64_encode($content_language . '~' . $feed_label . '~' . $offer_id), '+/', '-_'), '=');
    return 'accounts/' . $account_id . '/productInputs/' . $encoded;
  }

  /**
   * Inserts or replaces product inputs.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param string $data_source
   *   The data source name, "accounts/{a}/dataSources/{d}".
   * @param array<array-key, array<string, mixed>> $inputs
   *   ProductInput payloads keyed by the caller's ID.
   *
   * @return array<array-key, \Drupal\commerce_merchant_feed\MerchantApi\ApiResult>
   *   Results keyed by the caller's ID.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the whole batch cannot be sent (authentication, bad names).
   */
  public function insertProductInputs(array $credentials, string $data_source, array $inputs): array {
    $account = self::accountFromDataSource($data_source);
    $calls = [];
    foreach ($inputs as $key => $input) {
      $calls[$key] = [
        'method' => 'POST',
        'path' => '/products/v1/accounts/' . $account . '/productInputs:insert?' . http_build_query(['dataSource' => $data_source]),
        'body' => $input,
      ];
    }
    return $this->batch($credentials, $calls);
  }

  /**
   * Deletes product inputs.
   *
   * A 404 counts as success: the product is gone either way.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param array<array-key, array{name: string, data_source: string}> $targets
   *   Resource names and their data sources, keyed by the caller's ID.
   *
   * @return array<array-key, \Drupal\commerce_merchant_feed\MerchantApi\ApiResult>
   *   Results keyed by the caller's ID.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the whole batch cannot be sent.
   */
  public function deleteProductInputs(array $credentials, array $targets): array {
    $calls = [];
    foreach ($targets as $key => $target) {
      self::accountFromDataSource($target['data_source']);
      if (!preg_match('#^accounts/\d+/productInputs/[A-Za-z0-9_~.-]+$#', $target['name'])) {
        throw new ApiException(sprintf('Refusing to delete the malformed product input name "%s".', $target['name']));
      }
      $calls[$key] = [
        'method' => 'DELETE',
        'path' => '/products/v1/' . $target['name'] . '?' . http_build_query(['dataSource' => $target['data_source']]),
      ];
    }
    $results = $this->batch($credentials, $calls);
    foreach ($results as $key => $result) {
      if ($result->status === 404) {
        $results[$key] = new ApiResult(200, $result->body);
      }
    }
    return $results;
  }

  /**
   * Reads a data source, to check the feed's connection settings.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param string $data_source
   *   The data source name.
   *
   * @return array<string, mixed>
   *   The DataSource resource.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the call fails.
   */
  public function getDataSource(array $credentials, string $data_source): array {
    self::accountFromDataSource($data_source);
    return $this->call($credentials, 'GET', '/datasources/v1/' . $data_source);
  }

  /**
   * Lists processed products with their status, one page at a time.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param string $account_id
   *   The Merchant Center account ID.
   * @param string|null $page_token
   *   The token of the page to read, or NULL for the first.
   * @param int $page_size
   *   Products per page, at most 1000.
   *
   * @return array<string, mixed>
   *   The response: "products" and, when more follow, "nextPageToken".
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the call fails.
   */
  public function listProducts(array $credentials, string $account_id, ?string $page_token, int $page_size = 250): array {
    if (!ctype_digit($account_id)) {
      throw new ApiException('The Merchant Center account ID must be digits only.');
    }
    $query = ['pageSize' => max(1, min(1000, $page_size))];
    if ($page_token !== NULL && $page_token !== '') {
      $query['pageToken'] = $page_token;
    }
    return $this->call($credentials, 'GET', '/products/v1/accounts/' . $account_id . '/products?' . http_build_query($query));
  }

  /**
   * Registers the Google Cloud project with the Merchant Center account.
   *
   * Google requires this once per project before any other call.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param string $account_id
   *   The Merchant Center account ID.
   * @param string $developer_email
   *   A person's address for API notices; a service account cannot receive
   *   mail, so Google refuses one here.
   *
   * @return array<string, mixed>
   *   The DeveloperRegistration resource.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the call fails.
   */
  public function registerGcp(array $credentials, string $account_id, string $developer_email): array {
    if (!ctype_digit($account_id)) {
      throw new ApiException('The Merchant Center account ID must be digits only.');
    }
    return $this->call($credentials, 'POST', '/accounts/v1/accounts/' . $account_id . '/developerRegistration:registerGcp', ['developerEmail' => $developer_email]);
  }

  /**
   * Sends calls through the batch endpoint, retrying what is retryable.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param array<array-key, array{method: string, path: string, body?: array<string, mixed>|null}> $calls
   *   Calls keyed by the caller's ID.
   *
   * @return array<array-key, \Drupal\commerce_merchant_feed\MerchantApi\ApiResult>
   *   Results keyed by the caller's ID. Calls still failing with a retryable
   *   status after the retry budget have a retryable result.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the batch as a whole is refused for a reason retrying cannot fix.
   */
  protected function batch(array $credentials, array $calls): array {
    $results = [];
    foreach (array_chunk($calls, self::MAX_BATCH, TRUE) as $chunk) {
      $results += $this->sendWithRetries($credentials, $chunk);
    }
    return $results;
  }

  /**
   * Sends one batch of up to MAX_BATCH calls with retries.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param array<array-key, array{method: string, path: string, body?: array<string, mixed>|null}> $calls
   *   Calls keyed by the caller's ID.
   *
   * @return array<array-key, \Drupal\commerce_merchant_feed\MerchantApi\ApiResult>
   *   The results.
   */
  protected function sendWithRetries(array $credentials, array $calls): array {
    $results = [];
    // Content-IDs must be header-safe; callers' keys may not be.
    $pending = [];
    $index = 0;
    foreach ($calls as $key => $call) {
      $pending['c' . $index++] = ['key' => $key, 'call' => $call];
    }
    $waited = 0.0;
    $retried_auth = FALSE;

    for ($attempt = 1; $pending; $attempt++) {
      $boundary = 'batch_' . Crypt::randomBytesBase64(12);
      $boundary = strtr($boundary, '+/=', 'xyz');
      $body = MultipartBatch::build(array_map(static fn (array $entry): array => $entry['call'], $pending), $boundary);
      $retry_after = 0;
      try {
        $response = $this->httpClient->request('POST', self::BASE_URL . self::PRODUCTS_BATCH_PATH, [
          'headers' => [
            'Authorization' => 'Bearer ' . $this->tokenProvider->getToken($credentials),
            'Content-Type' => 'multipart/mixed; boundary=' . $boundary,
          ],
          'body' => $body,
          'http_errors' => FALSE,
          'allow_redirects' => FALSE,
        ]);
        $status = $response->getStatusCode();
      }
      catch (GuzzleException $e) {
        $response = NULL;
        $status = 0;
      }

      if ($response !== NULL && $status === 401 && !$retried_auth) {
        // The token may have been revoked or expired early; fetch one more.
        $this->tokenProvider->reset();
        $retried_auth = TRUE;
        $attempt--;
        continue;
      }

      if ($response !== NULL && $status >= 200 && $status < 300) {
        try {
          $parts = MultipartBatch::parse($response->getHeaderLine('Content-Type'), (string) $response->getBody());
        }
        catch (\UnexpectedValueException $e) {
          throw new ApiException('The Merchant API returned a batch response this module cannot read.', $status, FALSE, 0, $e);
        }
        $still_pending = [];
        foreach ($pending as $content_id => $entry) {
          $part = $parts[$content_id] ?? NULL;
          $result = $part ? $this->result($part) : new ApiResult(0, [], 'No response for this call in the batch.');
          if ($result->isRetryable()) {
            $still_pending[$content_id] = $entry;
            $retry_after = max($retry_after, $result->retryAfter);
          }
          $results[$entry['key']] = $result;
        }
        $pending = $still_pending;
      }
      elseif ($response !== NULL && !RetryPolicy::isRetryable($status)) {
        $error = $this->result($response);
        throw new ApiException(sprintf('The Merchant API refused the batch request (HTTP %d): %s', $status, $error->error), $status);
      }
      else {
        // Transport failure, 429 or a server error for the whole batch.
        $error = $response !== NULL ? $this->result($response) : new ApiResult(0, [], 'The Merchant API could not be reached.');
        $retry_after = $error->retryAfter;
        foreach ($pending as $entry) {
          $results[$entry['key']] = $error;
        }
      }

      if (!$pending) {
        break;
      }
      if ($attempt >= $this->retryPolicy->maxAttempts || $this->retryPolicy->hintExceedsBudget($retry_after, $waited)) {
        break;
      }
      $delay = $this->retryPolicy->delay($attempt, $retry_after);
      if ($waited + $delay > $this->retryPolicy->maxTotalWait) {
        break;
      }
      $this->logger->notice('Merchant API: @count calls failed with a retryable status; retrying in @delay seconds (attempt @attempt).', [
        '@count' => count($pending),
        '@delay' => round($delay, 1),
        '@attempt' => $attempt + 1,
      ]);
      $this->pause->wait($delay);
      $waited += $delay;
    }
    return $results;
  }

  /**
   * Makes one direct (non-batch) call.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path below BASE_URL.
   * @param array<string, mixed>|null $body
   *   The JSON body, if any.
   *
   * @return array<string, mixed>
   *   The decoded response.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the call fails after retries.
   */
  protected function call(array $credentials, string $method, string $path, ?array $body = NULL): array {
    $waited = 0.0;
    for ($attempt = 1;; $attempt++) {
      $options = [
        'headers' => ['Authorization' => 'Bearer ' . $this->tokenProvider->getToken($credentials)],
        'http_errors' => FALSE,
        'allow_redirects' => FALSE,
      ];
      if ($body !== NULL) {
        $options['json'] = $body;
      }
      try {
        $response = $this->httpClient->request($method, self::BASE_URL . $path, $options);
        $result = $this->result($response);
      }
      catch (GuzzleException) {
        $result = new ApiResult(0, [], 'The Merchant API could not be reached.');
      }
      if ($result->isSuccess()) {
        return $result->body;
      }
      $delay = $this->retryPolicy->delay($attempt, $result->retryAfter);
      if (!$result->isRetryable() || $attempt >= $this->retryPolicy->maxAttempts || $this->retryPolicy->hintExceedsBudget($result->retryAfter, $waited) || $waited + $delay > $this->retryPolicy->maxTotalWait) {
        throw new ApiException(sprintf('Merchant API call failed (HTTP %d): %s', $result->status, $result->error), $result->status, $result->isRetryable(), $result->retryAfter);
      }
      $this->pause->wait($delay);
      $waited += $delay;
    }
  }

  /**
   * Converts a (nested) response into a result.
   */
  protected function result(ResponseInterface $response): ApiResult {
    $status = $response->getStatusCode();
    $body = MultipartBatch::json($response);
    $error = '';
    if ($status < 200 || $status >= 300) {
      $error = (string) ($body['error']['message'] ?? $response->getReasonPhrase());
      $error = mb_substr(trim(strip_tags($error)), 0, 1000);
    }
    $now = $this->time->getCurrentTime();
    $retry_after = max(
      RetryPolicy::parseRetryAfter($response->getHeaderLine('Retry-After'), $now),
      RetryPolicy::retryInfoSeconds($body),
    );
    if ($status === 429 && RetryPolicy::isDailyQuota($body)) {
      // Retrying a daily quota every minute only burns more of tomorrow's.
      $retry_after = max($retry_after, RetryPolicy::secondsUntilDailyReset($now));
    }
    return new ApiResult($status, $body, $error, $retry_after);
  }

  /**
   * Validates a data source name and returns its account ID.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When the name is malformed.
   */
  public static function accountFromDataSource(string $data_source): string {
    if (!preg_match('#^accounts/(\d+)/dataSources/\d+$#', $data_source, $matches)) {
      throw new ApiException(sprintf('"%s" is not a data source name of the form accounts/{account}/dataSources/{id}.', $data_source));
    }
    return $matches[1];
  }

}

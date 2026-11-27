<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

use Drupal\Component\Datetime\TimeInterface;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\ClientInterface;

/**
 * Exchanges a service account key for an OAuth 2.0 access token.
 *
 * Uses google/auth's service account flow (a signed JWT exchanged at
 * oauth2.googleapis.com, a URL fixed in that library, never read from the key)
 * through Drupal's HTTP client, so tests can mock it.
 *
 * Tokens are kept in memory for the life of the process only. A bearer token
 * is a credential, so it is never written to the database or cache.
 */
class AccessTokenProvider {

  /**
   * The OAuth scope of the Merchant API.
   */
  public const SCOPE = 'https://www.googleapis.com/auth/content';

  /**
   * Tokens by key fingerprint.
   *
   * @var array<string, array{token: string, expires: int}>
   */
  protected array $tokens = [];

  /**
   * Constructs the provider.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected ClientInterface $httpClient,
    protected TimeInterface $time,
  ) {}

  /**
   * Returns a valid access token.
   *
   * @param array<string, mixed> $credentials
   *   The service account key.
   *
   * @throws \Drupal\commerce_merchant_feed\MerchantApi\ApiException
   *   When Google refuses the key.
   */
  public function getToken(array $credentials): string {
    $fingerprint = hash('sha256', ($credentials['client_email'] ?? '') . '|' . ($credentials['private_key_id'] ?? '') . '|' . ($credentials['private_key'] ?? ''));
    $now = $this->time->getCurrentTime();
    if (isset($this->tokens[$fingerprint]) && $this->tokens[$fingerprint]['expires'] > $now + 60) {
      return $this->tokens[$fingerprint]['token'];
    }
    try {
      $google = new ServiceAccountCredentials(self::SCOPE, $credentials);
      // FALSE: never let the library log requests, which carry the assertion.
      $result = $google->fetchAuthToken(HttpHandlerFactory::build($this->httpClient, FALSE));
    }
    catch (\Throwable $e) {
      $status = method_exists($e, 'getResponse') && $e->getResponse() ? (int) $e->getResponse()->getStatusCode() : 0;
      throw new ApiException(sprintf('Google refused the service account key (%s). Check that the key is current and its account has access to Merchant Center.', $status ? 'HTTP ' . $status : get_class($e)), $status, $status === 0 || $status >= 500, 0, $e);
    }
    if (empty($result['access_token']) || !is_string($result['access_token'])) {
      throw new ApiException('Google returned no access token for the service account key.');
    }
    $this->tokens[$fingerprint] = [
      'token' => $result['access_token'],
      'expires' => $now + (int) ($result['expires_in'] ?? 3600),
    ];
    return $result['access_token'];
  }

  /**
   * Forgets cached tokens, e.g. after Google answered 401.
   */
  public function reset(): void {
    $this->tokens = [];
  }

}

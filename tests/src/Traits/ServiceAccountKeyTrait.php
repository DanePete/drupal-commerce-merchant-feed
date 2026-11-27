<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Traits;

/**
 * Makes a throwaway Google service account key for tests.
 *
 * The RSA key is generated per test run rather than committed, so no private
 * key ever sits in the repository (and secret scanners stay quiet).
 */
trait ServiceAccountKeyTrait {

  /**
   * The generated key JSON, shared within one test.
   */
  protected ?string $serviceAccountJson = NULL;

  /**
   * Returns a service account key JSON with a fresh RSA key.
   */
  protected function serviceAccountJson(): string {
    if ($this->serviceAccountJson !== NULL) {
      return $this->serviceAccountJson;
    }
    $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->assertNotFalse($resource, 'An RSA key could be generated.');
    openssl_pkey_export($resource, $pem);
    return $this->serviceAccountJson = (string) json_encode([
      'type' => 'service_account',
      'project_id' => 'acme-feeds',
      'private_key_id' => 'acme-key-1',
      'private_key' => $pem,
      'client_email' => 'feeds@acme-feeds.iam.gserviceaccount.example.test',
      'client_id' => '1000000000000000000001',
      'token_uri' => 'https://oauth2.googleapis.com/token',
    ]);
  }

}

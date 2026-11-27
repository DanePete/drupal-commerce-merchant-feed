<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\MerchantApi;

use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\key\KeyRepositoryInterface;

/**
 * Reads a Google service account key from the Key module.
 *
 * Only "service_account" keys are accepted. Other Google credential types
 * (workload identity federation, user credentials) can make the client call
 * URLs taken from the key itself, including cloud metadata addresses, which
 * this module will not do on an administrator's say-so.
 */
class CredentialsLoader {

  /**
   * Constructs the loader.
   *
   * @param \Drupal\key\KeyRepositoryInterface $keyRepository
   *   The key repository.
   */
  public function __construct(protected KeyRepositoryInterface $keyRepository) {}

  /**
   * Loads and checks the service account key.
   *
   * @param string|null $key_id
   *   The Key entity ID.
   *
   * @return array<string, mixed>
   *   The decoded key JSON.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the key is missing or not a service account key.
   */
  public function load(?string $key_id): array {
    if ($key_id === NULL || $key_id === '') {
      throw new FeedConfigurationException('No Merchant API credentials key is selected.');
    }
    $key = $this->keyRepository->getKey($key_id);
    if ($key === NULL) {
      throw new FeedConfigurationException(sprintf('The Merchant API credentials key "%s" does not exist.', $key_id));
    }
    $problem = self::problem((string) $key->getKeyValue());
    if ($problem !== NULL) {
      throw new FeedConfigurationException(sprintf('The Merchant API credentials key "%s" is not usable: %s', $key_id, $problem));
    }
    return json_decode((string) $key->getKeyValue(), TRUE);
  }

  /**
   * Describes what is wrong with a key value, or returns NULL when it is OK.
   *
   * The returned text never repeats any part of the key.
   */
  public static function problem(string $value): ?string {
    if (trim($value) === '') {
      return 'the key value is empty.';
    }
    $json = json_decode($value, TRUE);
    if (!is_array($json)) {
      return 'the key value is not JSON. Paste the service account key file downloaded from Google Cloud.';
    }
    if (($json['type'] ?? NULL) !== 'service_account') {
      return 'the key is not a service account key (its "type" must be "service_account").';
    }
    foreach (['client_email', 'private_key'] as $field) {
      if (empty($json[$field]) || !is_string($json[$field])) {
        return sprintf('the key has no "%s".', $field);
      }
    }
    if (!str_contains($json['private_key'], 'PRIVATE KEY')) {
      return 'the "private_key" is not a PEM private key.';
    }
    return NULL;
  }

}

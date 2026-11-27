<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Plugin\KeyType;

use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\key\Attribute\KeyType;
use Drupal\key\Plugin\KeyTypeBase;

/**
 * A Google service account key for the Merchant API.
 *
 * Checks on save that the value is a service account JSON key, so a pasted
 * API key or OAuth client file is caught at once rather than on the first
 * push.
 */
#[KeyType(
  id: 'merchant_api_credentials',
  label: new TranslatableMarkup('Google service account (Merchant API)'),
  description: new TranslatableMarkup('The JSON key file of a Google Cloud service account that has access to the Merchant Center account.'),
  group: 'authentication',
  key_value: [
    'plugin' => 'textarea_field',
  ],
)]
final class MerchantApiCredentials extends KeyTypeBase {

  /**
   * Service account keys are created by Google, never generated here.
   *
   * @param array<string, mixed> $configuration
   *   The key type configuration.
   *
   * @return string
   *   An empty value.
   */
  public static function generateKeyValue(array $configuration) {
    return '';
  }

  /**
   * Refuses values that are not a service account key.
   *
   * @param array<mixed> $form
   *   The key form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $key_value
   *   The key value.
   */
  public function validateKeyValue(array $form, FormStateInterface $form_state, $key_value): void {
    if ((string) $key_value === '') {
      return;
    }
    $problem = CredentialsLoader::problem((string) $key_value);
    if ($problem !== NULL) {
      $element = $form['settings']['input_section']['key_input_settings']['key_value'] ?? $form;
      $form_state->setError($element, new TranslatableMarkup('This is not a usable service account key: @problem', ['@problem' => $problem]));
    }
  }

}

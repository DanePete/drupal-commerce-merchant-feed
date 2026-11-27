<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Install-time requirements: the PHP extensions the feeds need.
 */
final class CommerceMerchantFeedRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  public static function getRequirements(): array {
    $requirements = [];
    // XMLWriter escapes the XML feed; OpenSSL signs the service account JWT.
    $missing = [
      'xmlwriter' => !class_exists(\XMLWriter::class),
      'openssl' => !function_exists('openssl_sign'),
    ];
    foreach (array_keys(array_filter($missing)) as $extension) {
      $requirements['commerce_merchant_feed_' . $extension] = [
        'title' => new TranslatableMarkup('Commerce Merchant Feed: PHP @extension', ['@extension' => $extension]),
        'description' => new TranslatableMarkup('The PHP @extension extension is required.', ['@extension' => $extension]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirements;
  }

}

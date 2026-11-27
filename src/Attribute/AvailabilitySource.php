<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an availability source plugin.
 *
 * Plugin namespace: Plugin\AvailabilitySource.
 *
 * @see \Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AvailabilitySource extends Plugin {

  /**
   * Constructs an availability source attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The administrative label.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) A description for the feed form.
   * @param string[] $requires
   *   (optional) Modules that must be installed for the plugin to be offered.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly array $requires = [],
    public readonly ?string $deriver = NULL,
  ) {}

}

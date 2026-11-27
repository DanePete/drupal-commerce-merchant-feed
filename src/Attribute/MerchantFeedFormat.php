<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a merchant feed file format plugin.
 *
 * Plugin namespace: Plugin\MerchantFeedFormat.
 *
 * @see \Drupal\commerce_merchant_feed\Plugin\MerchantFeedFormat\FeedFormatInterface
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class MerchantFeedFormat extends Plugin {

  /**
   * Constructs a format attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The administrative label.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   Who consumes the format.
   * @param string $filename
   *   The file name the feed is written to and served under. It forms the
   *   last segment of the feed URL, so it must stay stable.
   * @param string $mimeType
   *   The Content-Type the file is served with.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly TranslatableMarkup $description,
    public readonly string $filename,
    public readonly string $mimeType,
    public readonly ?string $deriver = NULL,
  ) {}

}

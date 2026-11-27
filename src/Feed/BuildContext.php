<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\image\ImageStyleInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Everything item building needs that is the same for every item of a feed.
 *
 * Prepared once per chunk so a chunk does not reload the store, plugin and
 * image style per variation.
 */
final class BuildContext {

  /**
   * Constructs the build context.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param \Drupal\commerce_store\Entity\StoreInterface $store
   *   The feed's store.
   * @param \Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface $availability
   *   The configured availability source.
   * @param \Drupal\Core\Language\LanguageInterface $language
   *   The content language.
   * @param \Drupal\commerce_merchant_feed\Feed\FeedContext $feedContext
   *   The feed-level facts for formats.
   * @param \Drupal\image\ImageStyleInterface|null $imageStyle
   *   The image style for image links, if any.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   The clean anonymous request items are built in, one per run.
   */
  public function __construct(
    public readonly MerchantFeedInterface $feed,
    public readonly StoreInterface $store,
    public readonly AvailabilitySourceInterface $availability,
    public readonly LanguageInterface $language,
    public readonly FeedContext $feedContext,
    public readonly ?ImageStyleInterface $imageStyle = NULL,
    public readonly ?Request $request = NULL,
  ) {}

}

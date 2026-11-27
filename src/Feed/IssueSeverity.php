<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

/**
 * How serious a feed issue is.
 */
enum IssueSeverity: string {

  // The item is left out of the feed.
  case Error = 'error';

  // The item is syndicated, but a value was shortened, dropped or is missing.
  case Warning = 'warning';

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Exception;

/**
 * Thrown when a feed cannot run because its configuration is broken.
 *
 * For example the store or content language it names no longer exists. The
 * message is shown to administrators and logged; it carries no personal data.
 */
final class FeedConfigurationException extends \RuntimeException {}

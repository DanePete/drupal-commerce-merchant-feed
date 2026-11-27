<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\FeedFormat;

use Drupal\commerce_merchant_feed\Feed\FeedContext;
use Drupal\commerce_merchant_feed\Feed\FeedItem;
use Drupal\Component\Plugin\PluginInspectionInterface;

/**
 * Serializes feed items into one file format.
 *
 * A feed file is written in many chunks, possibly by different PHP processes,
 * by appending header(), then item() for each item, then footer(). So a format
 * must be stateless: everything it needs comes from the arguments.
 */
interface FeedFormatInterface extends PluginInspectionInterface {

  /**
   * Returns the administrative label.
   */
  public function label(): string;

  /**
   * Returns the file name the feed is written to and served under.
   */
  public function getFilename(): string;

  /**
   * Returns the Content-Type the file is served with.
   */
  public function getMimeType(): string;

  /**
   * Returns the text that opens the file.
   */
  public function header(FeedContext $context): string;

  /**
   * Returns one serialized item, including its trailing line break.
   */
  public function item(FeedItem $item, FeedContext $context): string;

  /**
   * Returns the text that closes the file.
   */
  public function footer(FeedContext $context): string;

  /**
   * Returns attributes this format's consumer requires beyond Google's.
   *
   * An item without one is left out of this format's file only, with a
   * warning in the report.
   *
   * @return list<string>
   *   Attribute names.
   */
  public function requiredAttributes(): array;

}

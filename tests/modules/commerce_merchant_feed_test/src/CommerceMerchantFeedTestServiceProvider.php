<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed_test;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Fakes Google, real waits and the clock for the module's tests.
 *
 * The HTTP client talks to FakeGoogle, pauses are recorded instead of slept,
 * and kernel tests can move the clock forward (TestTime).
 */
final class CommerceMerchantFeedTestServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('commerce_merchant_feed.http_client')) {
      $container->getDefinition('commerce_merchant_feed.http_client')
        ->setFactory([FakeGoogle::class, 'client'])
        ->setArguments([new Reference('commerce_merchant_feed_test.fake_google')]);
    }
    if ($container->hasDefinition('datetime.time')) {
      $container->getDefinition('datetime.time')->setClass(TestTime::class);
    }
    if ($container->hasDefinition('commerce_merchant_feed.pause')) {
      $container->getDefinition('commerce_merchant_feed.pause')
        ->setClass(RecordingPause::class)
        ->setArguments([new Reference('state')]);
    }
  }

}

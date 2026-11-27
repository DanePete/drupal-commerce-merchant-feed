<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Functional;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks access to every administrative route.
 */
#[CoversNothing]
#[Group('commerce_merchant_feed')]
#[RunTestsInSeparateProcesses]
final class AdminAccessTest extends MerchantFeedBrowserTestBase {

  /**
   * Routes and whether a report viewer may open them.
   */
  private const PATHS = [
    'admin/commerce/config/merchant-feeds' => FALSE,
    'admin/commerce/config/merchant-feeds/add' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us/delete' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us/run/generate' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us/run/validate' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us/run/push' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us/run/purge' => FALSE,
    'admin/commerce/config/merchant-feeds/acme_us/report' => TRUE,
  ];

  /**
   * Anonymous users and the unprivileged are denied; permissions grant.
   */
  public function testRouteAccess(): void {
    $this->createFeed();
    $accounts = [
      'anonymous' => NULL,
      'customer' => $this->drupalCreateUser(['view commerce_product']),
      'viewer' => $this->drupalCreateUser(['view commerce_merchant_feed reports']),
      'admin' => $this->drupalCreateUser(['administer commerce_merchant_feed', 'administer commerce_store']),
    ];
    foreach ($accounts as $name => $account) {
      if ($account) {
        $this->drupalLogin($account);
      }
      foreach (self::PATHS as $path => $viewer_allowed) {
        $allowed = $name === 'admin' || ($name === 'viewer' && $viewer_allowed);
        $this->drupalGet($path);
        $this->assertSession()->statusCodeEquals($allowed ? 200 : 403);
      }
      if ($account) {
        $this->drupalLogout();
      }
    }

    // An unknown pipeline is not a route.
    $this->drupalLogin($accounts['admin']);
    $this->drupalGet('admin/commerce/config/merchant-feeds/acme_us/run/delete-everything');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * The module's permissions are marked restricted where they should be.
   */
  public function testRestrictedPermission(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($permissions['administer commerce_merchant_feed']['restrict access']);
    $this->assertArrayNotHasKey('restrict access', $permissions['view commerce_merchant_feed reports']);
  }

}

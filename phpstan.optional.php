<?php

/**
 * @file
 * PHPStan settings that depend on which optional modules are installed.
 *
 * Commerce Stock is an optional integration with no Commerce 4 release, so a
 * Drupal 12 site cannot install it. Without it PHPStan cannot resolve the
 * classes the integration and its test name, and would report each as unknown.
 * Those two files are left out of the analysis only while the module is
 * missing; wherever it is installed they are analysed like everything else.
 */

declare(strict_types=1);

use Composer\InstalledVersions;

/**
 * Tells whether the Commerce Stock module is installed with this codebase.
 */
$commerce_stock_installed = static function (): bool {
  // The Composer autoloader is already loaded when PHPStan reads its config.
  if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('drupal/commerce_stock')) {
    return TRUE;
  }
  foreach (get_included_files() as $file) {
    if (str_ends_with($file, '/vendor/autoload.php')) {
      $root = dirname($file, 2);
      return glob($root . '/{web,docroot}/modules/*/commerce_stock/commerce_stock.info.yml', GLOB_BRACE) !== [];
    }
  }
  return FALSE;
};

$config = ['parameters' => []];
if (!$commerce_stock_installed()) {
  $config['parameters']['excludePaths'] = [
    'analyse' => [
      '*/src/Plugin/AvailabilitySource/CommerceStock.php',
      '*/tests/src/Kernel/CommerceStockAvailabilityTest.php',
    ],
  ];
}
return $config;

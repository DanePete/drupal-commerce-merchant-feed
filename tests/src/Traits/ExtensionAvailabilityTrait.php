<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_merchant_feed\Traits;

/**
 * Lets a test use whichever optional modules and themes the site has.
 *
 * Drupal 12 no longer ships Claro or Olivero, and Commerce Stock has no
 * Commerce 4 release, so a test that needs one of them must find out whether
 * it exists before the test site is installed, and say why it skips.
 */
trait ExtensionAvailabilityTrait {

  /**
   * Lists the machine names of the extensions of a type found on disk.
   *
   * This reads the info files itself rather than using ExtensionDiscovery,
   * which needs a file cache that does not exist before a test site boots, and
   * tests have to decide to skip before that.
   *
   * @param string $type
   *   Either "module" or "theme".
   *
   * @return string[]
   *   The machine names.
   */
  protected function availableExtensions(string $type): array {
    $root = $this->root ?? (defined('DRUPAL_ROOT') ? DRUPAL_ROOT : (string) getcwd());
    $names = [];
    $skipped = ['node_modules', 'vendor', 'tests', 'config'];
    foreach (['modules', 'themes', 'profiles', 'core/themes', 'core/modules'] as $directory) {
      if (!is_dir($root . '/' . $directory)) {
        continue;
      }
      // Contrib modules are symlinked into the codebase, so follow links.
      $tree = new \RecursiveIteratorIterator(
        new \RecursiveCallbackFilterIterator(
          new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
          static fn (\SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), $skipped, TRUE),
        ),
      );
      foreach ($tree as $file) {
        $name = $file->getFilename();
        if (!str_ends_with($name, '.info.yml')) {
          continue;
        }
        if (preg_match('/^type:\s*[\'"]?' . $type . '[\'"]?\s*$/m', (string) file_get_contents($file->getPathname()))) {
          $names[] = substr($name, 0, -strlen('.info.yml'));
        }
      }
    }
    return array_values(array_unique($names));
  }

  /**
   * Skips unless every named module is on disk.
   *
   * @param string[] $modules
   *   The machine names of the modules the test cannot run without.
   * @param string $reason
   *   Why they may be missing, for the skip message.
   */
  protected function requireModules(array $modules, string $reason): void {
    $missing = array_diff($modules, $this->availableExtensions('module'));
    if ($missing) {
      $this->markTestSkipped(sprintf('Not available here: %s (%s).', implode(', ', $missing), $reason));
    }
  }

  /**
   * Returns the first candidate theme that exists, or skips the test.
   *
   * Assign the result to $defaultTheme before parent::setUp(), which installs
   * the theme. Skips, naming the candidates, when none exists.
   *
   * @param string[] $candidates
   *   Theme machine names, in order of preference.
   *
   * @return string
   *   The theme's machine name.
   */
  protected function firstAvailableTheme(array $candidates): string {
    $available = $this->availableExtensions('theme');
    foreach ($candidates as $theme) {
      if (in_array($theme, $available, TRUE)) {
        return $theme;
      }
    }
    $this->markTestSkipped(sprintf('None of the themes %s exists in this Drupal version (Drupal 12 does not ship Claro or Olivero).', implode(', ', $candidates)));
  }

}

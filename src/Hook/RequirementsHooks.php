<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Hook;

use CommerceGuys\Addressing\Country\CountryRepositoryInterface;
use CommerceGuys\Addressing\Exception\UnknownCountryException;
use Drupal\commerce_price\Entity\CurrencyInterface;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Feed\ItemBuilder;
use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\commerce_merchant_feed\Run\FeedRunner;
use Drupal\commerce_merchant_feed\Run\IssueStore;
use Drupal\commerce_merchant_feed\Run\SyncStore;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Status report entries: one per enabled feed, at its worst severity.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * Countries whose shopping prices exclude sales tax, per Google's spec.
   */
  private const TAX_EXCLUSIVE_COUNTRIES = ['US', 'CA'];

  /**
   * Warn about products Google expires within this many seconds.
   */
  private const EXPIRY_WARNING = 7 * 86400;

  /**
   * Constructs the hooks.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_merchant_feed\Run\FeedRunner $runner
   *   The feed runner.
   * @param \Drupal\commerce_merchant_feed\Feed\ItemBuilder $itemBuilder
   *   The item builder.
   * @param \Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader $credentialsLoader
   *   The credentials loader.
   * @param \Drupal\commerce_merchant_feed\Run\IssueStore $issueStore
   *   The issue store.
   * @param \Drupal\commerce_merchant_feed\Run\SyncStore $syncStore
   *   The sync store.
   * @param \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface $streamWrapperManager
   *   The stream wrapper manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \CommerceGuys\Addressing\Country\CountryRepositoryInterface $countryRepository
   *   The country repository (CLDR data), for each country's currency.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FeedRunner $runner,
    protected ItemBuilder $itemBuilder,
    protected CredentialsLoader $credentialsLoader,
    protected IssueStore $issueStore,
    protected SyncStore $syncStore,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
    #[Autowire(service: 'address.country_repository')]
    protected CountryRepositoryInterface $countryRepository,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];
    foreach ($this->entityTypeManager->getStorage('commerce_merchant_feed')->loadMultiple() as $feed) {
      if ($feed instanceof MerchantFeedInterface && $feed->status()) {
        $requirements['commerce_merchant_feed_' . $feed->id()] = $this->feedRequirement($feed);
      }
    }
    return $requirements;
  }

  /**
   * Checks one feed.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  public function feedRequirement(MerchantFeedInterface $feed): array {
    $feed_id = (string) $feed->id();
    $problems = [];
    $severity = RequirementSeverity::OK;
    $raise = static function (RequirementSeverity $level, TranslatableMarkup $message) use (&$problems, &$severity): void {
      $problems[] = $message;
      if ($level->value > $severity->value) {
        $severity = $level;
      }
    };

    try {
      $context = $this->itemBuilder->prepare($feed);
      if (!in_array($feed->getTargetCountry(), self::TAX_EXCLUSIVE_COUNTRIES, TRUE) && !($context->store->hasField('prices_include_tax') && $context->store->get('prices_include_tax')->value)) {
        $raise(RequirementSeverity::Warning, $this->t('Google expects prices for @country to include VAT, but the store does not enter prices with tax included. This module does not add tax.', ['@country' => $feed->getTargetCountry()]));
      }
    }
    catch (FeedConfigurationException $e) {
      $raise(RequirementSeverity::Error, $this->t('The feed cannot run: @reason', ['@reason' => $e->getMessage()]));
    }
    $currency = $this->entityTypeManager->hasDefinition('commerce_currency') ? $this->entityTypeManager->getStorage('commerce_currency')->load($feed->getCurrencyCode()) : NULL;
    if ($currency instanceof CurrencyInterface && $currency->getFractionDigits() > 2) {
      $raise(RequirementSeverity::Info, $this->t('Google takes prices with at most two decimals, so @currency prices are rounded to two in the feed files; the product page may show one more digit.', ['@currency' => $feed->getCurrencyCode()]));
    }
    $country_currency = $this->countryCurrency($feed->getTargetCountry());
    if ($country_currency !== NULL && $country_currency !== $feed->getCurrencyCode()) {
      $raise(RequirementSeverity::Warning, $this->t('The feed targets @country, whose currency is @expected, but its prices are in @currency. Google converts prices into the local currency only in some countries; check its currency rules for @country.', [
        '@country' => $feed->getTargetCountry(),
        '@expected' => $country_currency,
        '@currency' => $feed->getCurrencyCode(),
      ]));
    }

    $site_url = $feed->getSiteUrl();
    if ($site_url === '' || str_contains($site_url, '://default')) {
      $raise(RequirementSeverity::Error, $this->t('No site URL is set, so links and images would point at the wrong host when cron or Drush builds the feed.'));
    }
    elseif (!str_starts_with($site_url, 'https://')) {
      $raise(RequirementSeverity::Warning, $this->t('The site URL does not use HTTPS.'));
    }

    if ($feed->getFormats()) {
      if (!$this->streamWrapperManager->isValidScheme($feed->getFileScheme())) {
        $raise(RequirementSeverity::Error, $this->t('The file system %scheme:// is not configured, so feed files cannot be written.', ['%scheme' => $feed->getFileScheme()]));
      }
      elseif ($feed->getAccessKeyId() !== NULL && $feed->getFileScheme() === 'public') {
        $raise(RequirementSeverity::Error, $this->t('The feed has a download token but its files are stored in the public file system, where anyone can fetch them without the token.'));
      }
      $this->checkRun($feed, FeedRunner::PIPELINE_GENERATE, $this->t('Generation'), $raise);
    }

    if ($feed->isMerchantApiEnabled()) {
      try {
        $this->credentialsLoader->load($feed->getCredentialsKeyId());
      }
      catch (FeedConfigurationException $e) {
        $raise(RequirementSeverity::Error, $this->t('Merchant API: @reason', ['@reason' => $e->getMessage()]));
      }
      $this->checkRun($feed, FeedRunner::PIPELINE_PUSH, $this->t('Merchant API push'), $raise);
      $failed = $this->syncStore->counts($feed_id)[SyncStore::FAILED] ?? 0;
      if ($failed > 0) {
        $raise(RequirementSeverity::Warning, $this->formatPlural($failed, 'Google refused 1 product on the last push.', 'Google refused @count products on the last push.'));
      }
      $expiring = $this->syncStore->countExpiring($feed_id, $this->time->getCurrentTime() + self::EXPIRY_WARNING);
      if ($expiring > 0) {
        $raise(RequirementSeverity::Warning, $this->formatPlural($expiring, 'Google expires 1 pushed product within a week unless it is pushed again. Pushes resend unchanged products after @days days; make sure pushes run.', 'Google expires @count pushed products within a week unless they are pushed again. Pushes resend unchanged products after @days days; make sure pushes run.', ['@days' => $feed->getRefreshDays()]));
      }
      $missing = $this->syncStore->googleCounts($feed_id)[SyncStore::GOOGLE_MISSING] ?? 0;
      if ($missing > 0) {
        $raise(RequirementSeverity::Warning, $this->formatPlural($missing, 'Merchant Center no longer lists 1 pushed product (expired or removed there); the next push sends it again.', 'Merchant Center no longer lists @count pushed products (expired or removed there); the next push sends them again.'));
      }
      $disapproved = $this->syncStore->googleCounts($feed_id)[SyncStore::GOOGLE_DISAPPROVED] ?? 0;
      if ($disapproved > 0) {
        $raise(RequirementSeverity::Warning, $this->formatPlural($disapproved, 'Merchant Center disapproved 1 product.', 'Merchant Center disapproved @count products.'));
      }
    }

    $value = $this->t('No completed run yet');
    $report_run = $this->runner->getReportRunId($feed_id);
    if ($report_run !== NULL) {
      $counts = $this->issueStore->counts($feed_id, $report_run);
      $value = $this->formatPlural($counts['error_items'], '1 product left out', '@count products left out');
      if ($counts['error_items'] > 0) {
        $raise(RequirementSeverity::Warning, $this->t('Some products are left out of the feed. <a href=":url">See the report</a>.', [':url' => Url::fromRoute('commerce_merchant_feed.report', ['commerce_merchant_feed' => $feed_id])->toString()]));
      }
    }

    $description = NULL;
    if ($problems) {
      $description = [
        '#theme' => 'item_list',
        '#items' => $problems,
      ];
    }
    return [
      'title' => $this->t('Merchant feed: @label', ['@label' => $feed->label()]),
      'value' => $value,
      'description' => $description,
      'severity' => $severity,
    ];
  }

  /**
   * Returns a country's currency from CLDR data, if it has one.
   */
  protected function countryCurrency(string $country_code): ?string {
    try {
      return $this->countryRepository->get($country_code)->getCurrencyCode();
    }
    catch (UnknownCountryException) {
      return NULL;
    }
  }

  /**
   * Checks a pipeline's last run and freshness.
   *
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   * @param string $pipeline
   *   The pipeline.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The pipeline label.
   * @param callable $raise
   *   Records a problem: fn(RequirementSeverity, TranslatableMarkup).
   */
  protected function checkRun(MerchantFeedInterface $feed, string $pipeline, TranslatableMarkup $label, callable $raise): void {
    $summary = $this->runner->getSummary((string) $feed->id(), $pipeline);
    if ($summary === NULL) {
      if (!$this->runner->isRunning((string) $feed->id(), $pipeline)) {
        $raise(RequirementSeverity::Warning, $this->t('@pipeline has never completed.', ['@pipeline' => $label]));
      }
      return;
    }
    if (empty($summary['success'])) {
      $raise(RequirementSeverity::Error, $this->t('@pipeline failed on @date: @error', [
        '@pipeline' => $label,
        '@date' => $this->dateFormatter->format((int) $summary['finished'], 'short'),
        '@error' => (string) $summary['error'],
      ]));
    }
    $interval = $feed->getInterval();
    $last_success = (int) ($summary['last_success'] ?? 0);
    if ($interval > 0 && $this->time->getCurrentTime() - $last_success > 2 * $interval + 3600) {
      $raise(RequirementSeverity::Warning, $this->t('@pipeline has not succeeded since @date. Is cron running?', [
        '@pipeline' => $label,
        '@date' => $last_success ? $this->dateFormatter->format($last_success, 'short') : $this->t('never'),
      ]));
    }
  }

}

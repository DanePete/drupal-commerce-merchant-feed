<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Form;

use CommerceGuys\Addressing\Country\CountryRepositoryInterface;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceManager;
use Drupal\commerce_merchant_feed\Entity\MerchantFeed;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Feed\AttributeDefinition;
use Drupal\commerce_merchant_feed\Feed\AttributeKind;
use Drupal\commerce_merchant_feed\Feed\AttributeRegistry;
use Drupal\commerce_merchant_feed\Feed\ValueExtractor;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager;
use Drupal\commerce_merchant_feed\MerchantApi\ApiException;
use Drupal\commerce_merchant_feed\MerchantApi\CredentialsLoader;
use Drupal\commerce_merchant_feed\MerchantApi\MerchantApiClient;
use Drupal\commerce_merchant_feed\Ui\ScrollableTable;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds and edits merchant feeds.
 *
 * Services are protected, non-readonly properties: entity forms are cached
 * and serialized between requests, and readonly or private properties do not
 * survive being restored.
 */
class MerchantFeedForm extends EntityForm {

  /**
   * Words in a field name or label that suggest a variant attribute.
   */
  protected const VARIANT_FIELD_WORDS = [
    // cspell:ignore colour
    'color' => ['color', 'colour'],
    'size' => ['size'],
    'material' => ['material'],
    'pattern' => ['pattern'],
  ];

  /**
   * Words accepted as a fixed yes/no value.
   */
  protected const BOOLEAN_WORDS = ['yes', 'no', 'true', 'false', '1', '0'];

  /**
   * Plain values copied straight from the form to the feed.
   */
  protected const PLAIN_VALUES = [
    'label',
    'id',
    'status',
    'description',
    'store',
    'content_language',
    'target_country',
    'currency_code',
    'seller_name',
    'file_scheme',
  ];

  /**
   * Fields that make no sense as attribute sources.
   */
  protected const UNUSABLE_FIELDS = [
    'uuid',
    'langcode',
    'default_langcode',
    'status',
    'uid',
    'product_id',
    'variation_id',
    'type',
    'variations',
    'stores',
    'path',
    'revision_translation_affected',
    'content_translation_source',
    'content_translation_outdated',
  ];

  /**
   * The language manager.
   */
  protected LanguageManagerInterface $languageManager;

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The format plugin manager.
   */
  protected FeedFormatManager $formatManager;

  /**
   * The availability source plugin manager.
   */
  protected AvailabilitySourceManager $availabilityManager;

  /**
   * The stream wrapper manager.
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The country repository.
   */
  protected CountryRepositoryInterface $countryRepository;

  /**
   * The credentials loader.
   */
  protected CredentialsLoader $credentialsLoader;

  /**
   * The Merchant API client.
   */
  protected MerchantApiClient $apiClient;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->entityFieldManager = $container->get('entity_field.manager');
    $form->formatManager = $container->get('plugin.manager.commerce_merchant_feed.format');
    $form->availabilityManager = $container->get('plugin.manager.commerce_merchant_feed.availability_source');
    $form->streamWrapperManager = $container->get('stream_wrapper_manager');
    $form->countryRepository = $container->get('address.country_repository');
    $form->credentialsLoader = $container->get('commerce_merchant_feed.credentials_loader');
    $form->apiClient = $container->get('commerce_merchant_feed.api_client');
    $form->languageManager = $container->get('language_manager');
    return $form;
  }

  /**
   * Returns the feed being edited.
   */
  protected function feed(): MerchantFeedInterface {
    assert($this->entity instanceof MerchantFeedInterface);
    return $this->entity;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);
    $feed = $this->feed();

    $form['general'] = [
      '#type' => 'details',
      '#title' => $this->t('Feed'),
      '#open' => TRUE,
    ];
    $form['general']['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#default_value' => $feed->label(),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#description' => $this->t('Also the title of the XML channel.'),
    ];
    $form['general']['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $feed->id(),
      '#machine_name' => [
        'exists' => [$this, 'exists'],
        'source' => ['general', 'label'],
      ],
      '#disabled' => !$feed->isNew(),
      '#description' => $this->t('Part of the feed URL, so it cannot change later.'),
    ];
    $form['general']['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $feed->status(),
      '#description' => $this->t('A disabled feed is not regenerated or pushed, and its file URL is refused.'),
    ];
    $form['general']['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $feed->getDescription(),
      '#rows' => 2,
    ];
    $form['general']['store'] = [
      '#type' => 'select',
      '#title' => $this->t('Store'),
      '#options' => $this->storeOptions(),
      '#default_value' => $feed->getStoreUuid(),
      '#required' => TRUE,
      '#description' => $this->t('Only products sold in this store are included, at the prices it charges anonymous visitors.'),
    ];
    $form['general']['product_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Product types'),
      '#options' => $this->productTypeOptions(),
      '#default_value' => $feed->getProductTypes(),
      '#description' => $this->t('Leave all unchecked to include every product type.'),
    ];
    $languages = [];
    foreach ($this->languageManager->getLanguages(LanguageInterface::STATE_CONFIGURABLE) as $language) {
      $languages[$language->getId()] = $language->getName();
    }
    $form['general']['content_language'] = [
      '#type' => 'select',
      '#title' => $this->t('Content language'),
      '#options' => $languages,
      '#default_value' => $feed->isNew() ? $this->languageManager->getDefaultLanguage()->getId() : $feed->getContentLanguage(),
      '#required' => TRUE,
      '#description' => $this->t('Titles, descriptions and links are taken in this language. Products without a translation are left out.'),
    ];
    $form['general']['target_country'] = [
      '#type' => 'select',
      '#title' => $this->t('Target country'),
      '#options' => $this->countryRepository->getList(),
      '#default_value' => $feed->getTargetCountry(),
      '#required' => TRUE,
    ];
    $form['general']['currency_code'] = [
      '#type' => 'select',
      '#title' => $this->t('Currency'),
      '#options' => $this->currencyOptions(),
      '#default_value' => $feed->getCurrencyCode(),
      '#required' => TRUE,
      '#description' => $this->t('Every price must already be in this currency; prices are never converted, and a variation priced in another currency is left out.'),
    ];
    $form['general']['feed_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Merchant Center feed label'),
      '#default_value' => $feed->isNew() ? '' : $feed->getFeedLabel(),
      '#maxlength' => 20,
      '#size' => 20,
      '#description' => $this->t('Up to 20 capital letters, digits, dashes or underscores. Leave empty to use the target country code.'),
    ];
    $form['general']['site_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Site URL'),
      '#default_value' => $feed->getSiteUrl() !== '' ? $feed->getSiteUrl() : $this->getRequest()->getSchemeAndHttpHost(),
      '#required' => TRUE,
      '#description' => $this->t('The public address of the shop, such as https://shop.example.test, with the subdirectory if Drupal is installed in one. Links and image URLs are built on it, because cron and Drush do not know the public host.'),
    ];
    $form['general']['seller_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Seller name'),
      '#default_value' => $feed->getSellerName(),
      '#maxlength' => 255,
      '#description' => $this->t('For the OpenAI feed. Leave empty to use the store name.'),
    ];

    $this->buildFilesSection($form, $feed);
    $this->buildMappingSection($form, $feed);
    $this->buildPriceSection($form, $feed);
    $this->buildAvailabilitySection($form, $form_state, $feed);
    $this->buildShippingSection($form, $feed);
    $this->buildApiSection($form, $feed);

    return $form;
  }

  /**
   * Adds the file output settings.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   */
  protected function buildFilesSection(array &$form, MerchantFeedInterface $feed): void {
    $form['files'] = [
      '#type' => 'details',
      '#title' => $this->t('Feed files'),
      '#open' => TRUE,
    ];
    $formats = [];
    foreach ($this->formatManager->getDefinitions() as $id => $definition) {
      $formats[$id] = $this->t('@label (@file)', ['@label' => $definition['label'], '@file' => $definition['filename']]);
    }
    // Discovery order follows the file system; keep the list stable.
    ksort($formats);
    $form['files']['formats'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Formats'),
      '#options' => $formats,
      '#default_value' => $feed->getFormats(),
      '#description' => $this->t('Each file is served at /merchant-feed/@id/FILE.', ['@id' => $feed->isNew() ? 'ID' : $feed->id()]),
    ];
    $schemes = $this->streamWrapperManager->getNames(StreamWrapperInterface::WRITE_VISIBLE);
    $form['files']['file_scheme'] = [
      '#type' => 'radios',
      '#title' => $this->t('Store files in'),
      '#options' => $schemes,
      '#default_value' => isset($schemes[$feed->getFileScheme()]) ? $feed->getFileScheme() : (isset($schemes['private']) ? 'private' : 'public'),
      '#description' => $this->t('Use the private file system for token-protected feeds; files in the public one can be fetched directly.'),
    ];
    $form['files']['access_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Download token'),
      '#key_filters' => ['type' => 'authentication'],
      '#empty_option' => $this->t('- None: the feed is public -'),
      '#default_value' => $feed->getAccessKeyId(),
      '#description' => $this->t('A Key holding a long random token. The feed is then served only to requests that send the token as the HTTP Basic password (any username, as Merchant Center does), as ?token=TOKEN in the URL, or in an "Authorization: Bearer TOKEN" header.'),
    ];
    $form['files']['interval'] = [
      '#type' => 'select',
      '#title' => $this->t('Regenerate'),
      '#options' => [
        0 => $this->t('Only when started by hand or Drush'),
        3600 => $this->t('Every hour'),
        21600 => $this->t('Every 6 hours'),
        43200 => $this->t('Every 12 hours'),
        86400 => $this->t('Every day'),
      ],
      '#default_value' => $feed->getInterval(),
      '#description' => $this->t('Cron starts a new run when this much time has passed since the last one ended. Also applies to Merchant API pushes.'),
    ];
    $form['files']['batch_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Variations per batch'),
      '#min' => 10,
      '#max' => 1000,
      '#default_value' => $feed->getBatchSize(),
      '#description' => $this->t('How many variations one queue item, batch step or Merchant API request handles.'),
    ];
    $style_options = [];
    if ($this->entityTypeManager->hasDefinition('image_style')) {
      foreach ($this->entityTypeManager->getStorage('image_style')->loadMultiple() as $style) {
        $style_options[$style->id()] = $style->label();
      }
    }
    $form['files']['image_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Image style'),
      '#options' => $style_options,
      '#empty_option' => $this->t('- Original images -'),
      '#default_value' => $feed->getImageStyle(),
      '#access' => $style_options !== [],
      '#description' => $this->t('Google needs at least 500 by 500 pixels for most products; do not pick a smaller style.'),
    ];
  }

  /**
   * Adds the attribute mapping table.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   */
  protected function buildMappingSection(array &$form, MerchantFeedInterface $feed): void {
    $form['attributes'] = [
      '#type' => 'details',
      '#title' => $this->t('Attributes'),
      '#open' => TRUE,
      '#description' => $this->t('Where each Google attribute comes from. Link, price, availability and handling times are always computed.'),
    ];
    $table = [
      '#type' => 'table',
      '#caption' => $this->t('Attribute sources'),
      '#header' => [$this->t('Attribute'), $this->t('Source'), $this->t('Fixed value')],
      '#tree' => TRUE,
      // Values stay at "mapping" although the table sits in a scroll box.
      '#parents' => ['mapping'],
    ];
    foreach (AttributeRegistry::configurable() as $name => $definition) {
      $entry = $feed->getAttributeSource($name);
      $options = $this->sourceOptions($definition);
      $default = $entry['source'] ?? ($feed->isNew() ? $this->defaultSource($definition, $options) : '');
      $row = [];
      $row['attribute'] = [
        '#type' => 'inline_template',
        // Breaks only after underscores, never inside a word with a hyphen
        // that is not part of the name.
        '#template' => '<span>{{ label }}</span> <code class="commerce-merchant-feed-name">{% for part in name|split("_") %}{{ part }}{% if not loop.last %}_<wbr>{% endif %}{% endfor %}</code>',
        '#context' => ['label' => $definition->label, 'name' => $name],
      ];
      $row['source'] = [
        '#type' => 'select',
        '#title' => $this->t('Source for @attribute', ['@attribute' => $definition->label]),
        '#title_display' => 'invisible',
        '#options' => $options,
        '#default_value' => $this->optionExists($options, $default) ? $default : '',
        '#required' => $definition->required && $definition->kind === AttributeKind::Computed,
      ];
      if ($definition->mappable && $definition->kind !== AttributeKind::Computed) {
        $row['value'] = [
          '#type' => $definition->kind === AttributeKind::Enum ? 'select' : 'textfield',
          '#title' => $this->t('Fixed value for @attribute', ['@attribute' => $definition->label]),
          '#title_display' => 'invisible',
          '#default_value' => $entry['value'] ?? '',
          '#size' => 30,
          '#maxlength' => 750,
          '#states' => [
            'visible' => [
              ':input[name="mapping[' . $name . '][source]"]' => ['value' => AttributeRegistry::SOURCE_STATIC],
            ],
          ],
        ];
        if ($definition->kind === AttributeKind::Enum) {
          $row['value']['#options'] = array_combine($definition->allowedValues, $definition->allowedValues);
          unset($row['value']['#size'], $row['value']['#maxlength']);
        }
        elseif ($definition->kind === AttributeKind::Boolean) {
          $row['value']['#description'] = $this->t('yes or no');
        }
        elseif ($definition->kind === AttributeKind::Weight) {
          $row['value']['#description'] = $this->t('For example "1.5 kg"; units lb, oz, g or kg.');
        }
      }
      else {
        $row['value'] = ['#markup' => ''];
      }
      $table[$name] = $row;
    }
    $form['attributes']['mapping'] = ScrollableTable::wrap($table, $this->t('Attribute sources'));
  }

  /**
   * Adds the price settings.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   */
  protected function buildPriceSection(array &$form, MerchantFeedInterface $feed): void {
    $form['price'] = [
      '#type' => 'details',
      '#title' => $this->t('Price'),
      '#open' => TRUE,
      '#description' => $this->t("Prices come from Commerce's price resolvers for an anonymous customer in the feed store, exactly as an anonymous visitor would see them."),
    ];
    $form['price']['use_list_price'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Publish a higher list price as the regular price, and the resolved price as the sale price'),
      '#default_value' => $feed->useListPrice(),
      '#description' => $this->t('Only if the list price is a price you actually charged. Google shows the difference as a discount; a list price that is a recommended retail price was never the regular price. In the EU, an announced reduction must refer to the lowest price of the previous 30 days.'),
    ];
    if ($this->moduleHandler->moduleExists('commerce_promotion')) {
      $form['price']['promotions'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Apply promotions, as the product page does'),
        '#default_value' => in_array('promotion', $feed->getPriceAdjustmentTypes(), TRUE),
        '#description' => $this->t("When a promotion lowers the price on the product page (Commerce's calculated price), the lower price is published as the sale price, so the feed matches the page. Only promotions an anonymous visitor gets apply: not those limited to customers, roles or coupons."),
      ];
    }
    $form['price']['probe'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Warn about price resolvers that read the logged-in user'),
      '#default_value' => $feed->isPriceProbeEnabled(),
      '#description' => $this->t('Prices are always resolved for an anonymous customer, as the anonymous current user, in a request with an empty session. This diagnostic resolves each price again as a logged-in account and warns when it changes, which means a resolver reads the current user instead of the price context. Resolvers that cache prices only by product can still leak: key any cache by customer. Doubles price resolution work.'),
    ];
  }

  /**
   * Adds the availability source settings.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   */
  protected function buildAvailabilitySection(array &$form, FormStateInterface $form_state, MerchantFeedInterface $feed): void {
    $form['availability'] = [
      '#type' => 'details',
      '#title' => $this->t('Availability'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $options = [];
    foreach ($this->availabilityManager->getDefinitions() as $id => $definition) {
      $options[$id] = $definition['label'];
    }
    $current = $this->availabilityManager->hasDefinition($feed->getAvailabilityPluginId()) ? $feed->getAvailabilityPluginId() : 'always_in_stock';
    $form['availability']['plugin'] = [
      '#type' => 'radios',
      '#title' => $this->t('Availability source'),
      '#options' => $options,
      '#default_value' => $current,
      '#required' => TRUE,
    ];
    foreach ($this->availabilityManager->getDefinitions() as $id => $definition) {
      if (!empty($definition['description'])) {
        $form['availability']['plugin'][$id]['#description'] = $definition['description'];
      }
      $plugin = $this->availabilityManager->createInstance($id, $id === $current ? $feed->getAvailabilityConfiguration() : []);
      assert($plugin instanceof AvailabilitySourceInterface);
      $subform = ['#parents' => ['availability', 'configuration', $id]];
      $built = $plugin->buildConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
      $children = array_diff(array_keys($built), ['#parents']);
      if ($children === []) {
        continue;
      }
      $form['availability']['configuration'][$id] = [
        '#type' => 'container',
        '#states' => [
          'visible' => [
            ':input[name="availability[plugin]"]' => ['value' => $id],
          ],
        ],
      ] + $built;
    }
  }

  /**
   * Adds the shipping settings.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   */
  protected function buildShippingSection(array &$form, MerchantFeedInterface $feed): void {
    $shipping = $feed->getShippingSettings();
    $form['shipping'] = [
      '#type' => 'details',
      '#title' => $this->t('Shipping'),
      '#open' => FALSE,
      '#tree' => TRUE,
      '#description' => $this->t('Business days, counted against the business days set in Merchant Center. A delivery promise module can supply them per variation; these are the defaults.'),
    ];
    $days = [
      'handling_min' => $this->t('Minimum handling time'),
      'handling_max' => $this->t('Maximum handling time'),
      'transit_min' => $this->t('Minimum transit time'),
      'transit_max' => $this->t('Maximum transit time'),
    ];
    foreach ($days as $key => $title) {
      $form['shipping'][$key] = [
        '#type' => 'number',
        '#title' => $title,
        '#min' => 0,
        '#max' => 365,
        '#field_suffix' => $this->t('business days'),
        '#default_value' => $shipping[$key],
      ];
    }
    $form['shipping']['handling_min']['#description'] = $this->t('0 means the order ships the day it is placed.');
    $form['shipping']['override'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Send a shipping rate with every item'),
      '#default_value' => $shipping['override'],
      '#description' => $this->t('Overrides the shipping settings of the Merchant Center account for these items, and is the only way to publish transit times per item. Prefer account-level shipping settings when they fit.'),
    ];
    $visible = ['visible' => [':input[name="shipping[override]"]' => ['checked' => TRUE]]];
    $form['shipping']['override_service'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Shipping service name'),
      '#default_value' => $shipping['override_service'],
      '#maxlength' => 100,
      '#states' => $visible,
    ];
    $form['shipping']['override_price'] = [
      '#type' => 'number',
      '#title' => $this->t('Shipping price'),
      '#min' => 0,
      '#step' => 0.01,
      '#default_value' => $shipping['override_price'],
      '#description' => $this->t('In the feed currency; 0 for free shipping.'),
      '#states' => $visible,
    ];
  }

  /**
   * Adds the Merchant API settings.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface $feed
   *   The feed.
   */
  protected function buildApiSection(array &$form, MerchantFeedInterface $feed): void {
    $data_source = $feed->getDataSourceName();
    $form['merchant_api'] = [
      '#type' => 'details',
      '#title' => $this->t('Merchant API'),
      '#open' => $feed->isMerchantApiEnabled(),
      '#tree' => TRUE,
      '#description' => $this->t('Pushes products to an API data source in Merchant Center, in addition to or instead of the files. The Google Cloud project must be registered with the account once (Drush: commerce-merchant-feed:register-gcp).'),
    ];
    $form['merchant_api']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Push to the Merchant API'),
      '#default_value' => $feed->isMerchantApiEnabled(),
    ];
    $visible = ['visible' => [':input[name="merchant_api[enabled]"]' => ['checked' => TRUE]]];
    $form['merchant_api']['account_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Merchant Center account ID'),
      '#default_value' => $feed->getMerchantAccountId(),
      '#maxlength' => 20,
      '#size' => 20,
      '#states' => $visible,
    ];
    $form['merchant_api']['data_source_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Data source ID'),
      '#default_value' => $data_source !== '' ? substr($data_source, strrpos($data_source, '/') + 1) : '',
      '#maxlength' => 20,
      '#size' => 20,
      '#description' => $this->t('The numeric ID of an API data source, from Merchant Center under Settings, Data sources.'),
      '#states' => $visible,
    ];
    $form['merchant_api']['credentials_key'] = [
      '#type' => 'key_select',
      '#title' => $this->t('Service account key'),
      '#key_filters' => ['type' => 'merchant_api_credentials'],
      '#default_value' => $feed->getCredentialsKeyId(),
      '#description' => $this->t('A Key of type "Google service account (Merchant API)". Add the email address of the service account as a user of the Merchant Center account.'),
      '#states' => $visible,
    ];
    $form['merchant_api']['push_on_save'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also push products soon after they are saved'),
      '#default_value' => $feed->isPushOnSave(),
      '#description' => $this->t('Saved variations and products, and Commerce Stock transactions, are sent on the next cron run without waiting for the scheduled push.'),
      '#states' => $visible,
    ];
    $form['merchant_api']['refresh_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Send unchanged products again after'),
      '#field_suffix' => $this->t('days'),
      '#min' => 1,
      '#max' => MerchantFeed::MAX_REFRESH_DAYS,
      '#default_value' => $feed->getRefreshDays(),
      '#description' => $this->t('Google removes products not sent for 30 days. Each product is re-sent after this many days, less up to a week so refreshes spread out. Needs a push at least daily.'),
      '#states' => $visible,
    ];
    // The limit guards feed files as well as pushes, so it has a section of
    // its own, shown whether or not the feed pushes; its values stay under
    // merchant_api, where the feed stores them.
    $form['deletion_limit'] = [
      '#type' => 'details',
      '#title' => $this->t('Deletion limit'),
      '#open' => FALSE,
      '#description' => $this->t('Merchant Center removes products missing from a fetched file, and a push deletes products that left the feed. A run that would remove more than this, usually after a permission, pricing or stock setting changed, stops instead and reports why. Removing them anyway takes an explicit confirmation.'),
    ];
    $form['deletion_limit']['max_delete_percent'] = [
      '#type' => 'number',
      '#title' => $this->t('Deletion limit per run'),
      '#parents' => ['merchant_api', 'max_delete_percent'],
      '#field_suffix' => $this->t('% of the products in Merchant Center'),
      '#min' => 0,
      '#max' => 100,
      '#default_value' => (int) ($feed->get('merchant_api')['max_delete_percent'] ?? MerchantFeed::DEFAULT_MAX_DELETE_PERCENT),
      '#description' => $this->t('Of the products pushed, or in the files published last. 100 means no limit.'),
    ];
    $form['deletion_limit']['max_delete_items'] = [
      '#type' => 'number',
      '#title' => $this->t('Removals always allowed per run'),
      '#parents' => ['merchant_api', 'max_delete_items'],
      '#min' => 0,
      '#default_value' => (int) ($feed->get('merchant_api')['max_delete_items'] ?? MerchantFeed::DEFAULT_MAX_DELETE_ITEMS),
      '#description' => $this->t('However small the catalog, this many products may be removed in one run without confirmation.'),
    ];
    $form['merchant_api']['check'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check connection'),
      '#submit' => ['::checkConnection'],
      '#limit_validation_errors' => [['merchant_api'], ['content_language'], ['target_country'], ['feed_label']],
      '#states' => $visible,
    ];
  }

  /**
   * Reads the data source with the entered settings and reports on it.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function checkConnection(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
    $values = (array) $form_state->getValue('merchant_api');
    $account = trim((string) ($values['account_id'] ?? ''));
    $data_source_id = trim((string) ($values['data_source_id'] ?? ''));
    if (!ctype_digit($account) || !ctype_digit($data_source_id)) {
      $this->messenger()->addError($this->t('Enter the numeric account and data source IDs first.'));
      return;
    }
    $name = 'accounts/' . $account . '/dataSources/' . $data_source_id;
    try {
      $credentials = $this->credentialsLoader->load($values['credentials_key'] ?? NULL);
      $data_source = $this->apiClient->getDataSource($credentials, $name);
    }
    catch (FeedConfigurationException | ApiException $e) {
      $this->messenger()->addError($this->t('The connection failed: @reason', ['@reason' => $e->getMessage()]));
      return;
    }
    $this->messenger()->addStatus($this->t('Connected. Data source: @name (input: @input).', [
      '@name' => (string) ($data_source['displayName'] ?? $name),
      '@input' => (string) ($data_source['input'] ?? $this->t('unknown')),
    ]));
    if (($data_source['input'] ?? 'API') !== 'API') {
      $this->messenger()->addError($this->t('This data source does not take API input; create an API data source in Merchant Center.'));
    }
    $primary = (array) ($data_source['primaryProductDataSource'] ?? []);
    $label = strtoupper(trim((string) $form_state->getValue('feed_label'))) ?: strtoupper((string) $form_state->getValue('target_country'));
    if (!empty($primary['feedLabel']) && $primary['feedLabel'] !== $label) {
      $this->messenger()->addWarning($this->t('The data source only accepts the feed label @expected; this feed sends @actual.', [
        '@expected' => $primary['feedLabel'],
        '@actual' => $label,
      ]));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $site_url = rtrim(trim((string) $form_state->getValue('site_url')), '/');
    $parts = parse_url($site_url);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], TRUE) || empty($parts['host']) || isset($parts['query']) || isset($parts['fragment']) || !UrlHelper::isValid($site_url, TRUE)) {
      $form_state->setErrorByName('site_url', $this->t('Enter the site URL as scheme and host, and the subdirectory if any, such as https://shop.example.test.'));
    }

    $feed_label = strtoupper(trim((string) $form_state->getValue('feed_label')));
    if ($feed_label !== '' && !preg_match('/^[A-Z0-9_-]{1,20}$/', $feed_label)) {
      $form_state->setErrorByName('feed_label', $this->t('The feed label may hold up to 20 capital letters, digits, dashes and underscores.'));
    }

    $langcode = (string) $form_state->getValue('content_language');
    if (!preg_match('/^[a-z]{2}(-|$)/', $langcode)) {
      $form_state->setErrorByName('content_language', $this->t('Google needs a two-letter ISO 639-1 language; @langcode has none.', ['@langcode' => $langcode]));
    }

    $formats = array_values(array_filter((array) $form_state->getValue('formats')));
    $api = (array) $form_state->getValue('merchant_api');
    if (!$formats && empty($api['enabled'])) {
      $form_state->setErrorByName('formats', $this->t('Choose at least one file format, or push to the Merchant API.'));
    }
    if ($formats && $form_state->getValue('access_key') && $form_state->getValue('file_scheme') === 'public') {
      $form_state->setErrorByName('file_scheme', $this->t('A download token only protects files outside the public file system. Choose another file system or remove the token.'));
    }

    foreach ((array) $form_state->getValue('mapping') as $name => $row) {
      if (!is_array($row) || ($row['source'] ?? '') !== AttributeRegistry::SOURCE_STATIC) {
        continue;
      }
      $error = $this->staticValueError(AttributeRegistry::get((string) $name), trim((string) ($row['value'] ?? '')));
      if ($error !== NULL) {
        $form_state->setErrorByName('mapping][' . $name . '][value', $error);
      }
    }

    $shipping = (array) $form_state->getValue('shipping');
    foreach (['handling', 'transit'] as $kind) {
      $min = $shipping[$kind . '_min'] ?? '';
      $max = $shipping[$kind . '_max'] ?? '';
      if ($min !== '' && $max !== '' && (int) $min > (int) $max) {
        $form_state->setErrorByName('shipping][' . $kind . '_min', $this->t('The minimum cannot exceed the maximum.'));
      }
    }
    if (!empty($shipping['override']) && !is_numeric($shipping['override_price'] ?? NULL)) {
      $form_state->setErrorByName('shipping][override_price', $this->t('A shipping rate needs a price; enter 0 for free shipping.'));
    }

    if (!empty($api['enabled'])) {
      if (!ctype_digit(trim((string) ($api['account_id'] ?? '')))) {
        $form_state->setErrorByName('merchant_api][account_id', $this->t('The Merchant Center account ID is a number.'));
      }
      if (!ctype_digit(trim((string) ($api['data_source_id'] ?? '')))) {
        $form_state->setErrorByName('merchant_api][data_source_id', $this->t('The data source ID is a number.'));
      }
      if (empty($api['credentials_key'])) {
        $form_state->setErrorByName('merchant_api][credentials_key', $this->t('Choose the service account key.'));
      }
    }

    $plugin = $this->availabilityPlugin($form_state);
    if ($plugin && isset($form['availability']['configuration'][$plugin->getPluginId()])) {
      $subform = &$form['availability']['configuration'][$plugin->getPluginId()];
      $plugin->validateConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
    }
  }

  /**
   * Explains why a fixed value cannot be used, or returns NULL.
   */
  protected function staticValueError(AttributeDefinition $definition, string $value): ?string {
    $arguments = ['@attribute' => $definition->label];
    if ($value === '') {
      return (string) $this->t('Enter the fixed value for @attribute.', $arguments);
    }
    $valid = match ($definition->kind) {
      AttributeKind::Enum => in_array($value, $definition->allowedValues, TRUE),
      AttributeKind::Boolean => in_array(strtolower($value), self::BOOLEAN_WORDS, TRUE),
      AttributeKind::Weight => (bool) preg_match('/^\d+(\.\d+)?\s*(lb|oz|g|kg)$/', $value),
      AttributeKind::Date => is_numeric($value) || strtotime($value) !== FALSE,
      AttributeKind::Image, AttributeKind::Images => $this->urlsValid($value),
      default => $definition->maxLength === NULL || mb_strlen($value) <= $definition->maxLength,
    };
    if ($valid) {
      return NULL;
    }
    return (string) match ($definition->kind) {
      AttributeKind::Enum => $this->t('@attribute must be one of: @allowed.', $arguments + [
        '@allowed' => implode(', ', $definition->allowedValues),
      ]),
      AttributeKind::Boolean => $this->t('@attribute must be yes or no.', $arguments),
      AttributeKind::Weight => $this->t('@attribute must be a number and a unit (lb, oz, g or kg), such as 1.5 kg.', $arguments),
      AttributeKind::Date => $this->t('@attribute must be a date, such as 2027-01-31.', $arguments),
      AttributeKind::Image, AttributeKind::Images => $this->t('@attribute must be absolute http or https URLs, separated by commas.', $arguments),
      default => $this->t('@attribute can be at most @max characters.', $arguments + ['@max' => $definition->maxLength]),
    };
  }

  /**
   * Whether every comma-separated URL is absolute http(s).
   */
  protected function urlsValid(string $value): bool {
    foreach (array_filter(array_map('trim', explode(',', $value))) as $url) {
      if (!preg_match('#^https?://#i', $url) || !UrlHelper::isValid($url, TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $plugin = $this->availabilityPlugin($form_state);
    if ($plugin && isset($form['availability']['configuration'][$plugin->getPluginId()])) {
      $subform = &$form['availability']['configuration'][$plugin->getPluginId()];
      $plugin->submitConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
    }
    parent::submitForm($form, $form_state);
    $feed = $this->feed();

    $mapping = [];
    foreach ((array) $form_state->getValue('mapping') as $name => $row) {
      $source = is_array($row) ? (string) ($row['source'] ?? '') : '';
      if ($source === '') {
        continue;
      }
      $mapping[$name] = ['source' => $source];
      if ($source === AttributeRegistry::SOURCE_STATIC) {
        $mapping[$name]['value'] = trim((string) $row['value']);
      }
    }
    $feed->set('mapping', $mapping);
    $feed->set('product_types', array_values(array_filter((array) $form_state->getValue('product_types'))));
    $feed->set('formats', array_values(array_filter((array) $form_state->getValue('formats'))));
    $feed->set('feed_label', strtoupper(trim((string) $form_state->getValue('feed_label'))));
    $feed->set('site_url', rtrim(trim((string) $form_state->getValue('site_url')), '/'));
    $feed->set('access_key', $form_state->getValue('access_key') ?: NULL);
    $feed->set('image_style', $form_state->getValue('image_style') ?: NULL);
    $feed->set('interval', (int) $form_state->getValue('interval'));
    $feed->set('batch_size', (int) $form_state->getValue('batch_size'));
    $adjustments = array_values(array_diff($feed->getPriceAdjustmentTypes(), ['promotion']));
    if ($form_state->getValue('promotions')) {
      $adjustments[] = 'promotion';
    }
    $feed->set('price', [
      'use_list_price' => (bool) $form_state->getValue('use_list_price'),
      'probe' => (bool) $form_state->getValue('probe'),
      'adjustments' => $adjustments,
    ]);
    $feed->set('availability', [
      'plugin' => $plugin ? $plugin->getPluginId() : 'always_in_stock',
      'configuration' => $plugin ? $plugin->getConfiguration() : [],
    ]);
    $shipping = (array) $form_state->getValue('shipping');
    $days = static fn (mixed $value): ?int => $value === '' || $value === NULL ? NULL : (int) $value;
    $feed->set('shipping', [
      'handling_min' => $days($shipping['handling_min'] ?? NULL),
      'handling_max' => $days($shipping['handling_max'] ?? NULL),
      'transit_min' => $days($shipping['transit_min'] ?? NULL),
      'transit_max' => $days($shipping['transit_max'] ?? NULL),
      'override' => !empty($shipping['override']),
      'override_service' => trim((string) ($shipping['override_service'] ?? '')),
      'override_price' => is_numeric($shipping['override_price'] ?? NULL) ? (string) $shipping['override_price'] : '',
    ]);
    $api = (array) $form_state->getValue('merchant_api');
    $feed->set('merchant_api', [
      'enabled' => !empty($api['enabled']),
      'account_id' => trim((string) ($api['account_id'] ?? '')),
      'data_source_id' => trim((string) ($api['data_source_id'] ?? '')),
      'credentials_key' => ($api['credentials_key'] ?? NULL) ?: NULL,
      'push_on_save' => !empty($api['push_on_save']),
      'refresh_days' => max(1, min(MerchantFeed::MAX_REFRESH_DAYS, (int) ($api['refresh_days'] ?? MerchantFeed::DEFAULT_REFRESH_DAYS))),
      'max_delete_percent' => max(0, min(100, (int) ($api['max_delete_percent'] ?? MerchantFeed::DEFAULT_MAX_DELETE_PERCENT))),
      'max_delete_items' => max(0, (int) ($api['max_delete_items'] ?? MerchantFeed::DEFAULT_MAX_DELETE_ITEMS)),
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $status = parent::save($form, $form_state);
    $feed = $this->feed();
    $this->messenger()->addStatus($status === SAVED_NEW
      ? $this->t('Created the %label merchant feed. Use Generate now or Validate to build it.', ['%label' => $feed->label()])
      : $this->t('Saved the %label merchant feed.', ['%label' => $feed->label()]));
    foreach (['image_link', 'brand'] as $attribute) {
      if ($feed->getAttributeSource($attribute) === NULL) {
        $this->messenger()->addWarning($this->t('No source is set for @attribute, which Google requires; items will be left out until one is.', ['@attribute' => $attribute]));
      }
    }
    $form_state->setRedirectUrl($feed->toUrl('collection'));
    return $status;
  }

  /**
   * Copies the plain values; submitForm() shapes the nested settings.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The feed.
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    assert($entity instanceof MerchantFeedInterface);
    foreach (self::PLAIN_VALUES as $key) {
      if ($form_state->hasValue($key)) {
        $entity->set($key, $form_state->getValue($key));
      }
    }
  }

  /**
   * Machine name callback: whether a feed ID is taken.
   */
  public function exists(string $id): bool {
    return (bool) $this->entityTypeManager->getStorage('commerce_merchant_feed')->load($id);
  }

  /**
   * Returns the selected availability plugin, configured from the form.
   */
  protected function availabilityPlugin(FormStateInterface $form_state): ?AvailabilitySourceInterface {
    $id = (string) $form_state->getValue(['availability', 'plugin']);
    if (!$this->availabilityManager->hasDefinition($id)) {
      return NULL;
    }
    $configuration = $id === $this->feed()->getAvailabilityPluginId() ? $this->feed()->getAvailabilityConfiguration() : [];
    $plugin = $this->availabilityManager->createInstance($id, $configuration);
    return $plugin instanceof AvailabilitySourceInterface ? $plugin : NULL;
  }

  /**
   * Returns the sources an attribute can choose from.
   *
   * @return array<string, mixed>
   *   Options, grouped.
   */
  protected function sourceOptions(AttributeDefinition $definition): array {
    $options = [];
    if (!($definition->required && $definition->kind === AttributeKind::Computed)) {
      $options[''] = (string) $this->t('- Not set -');
    }
    $computed = [];
    foreach ($definition->computedSources as $id => $label) {
      $computed[$id] = (string) $label;
    }
    if ($computed) {
      $options[(string) $this->t('Computed')] = $computed;
    }
    if ($definition->mappable && $definition->kind !== AttributeKind::Computed) {
      foreach (['variation' => 'commerce_product_variation', 'product' => 'commerce_product'] as $owner => $entity_type_id) {
        $fields = [];
        foreach ($this->entityFieldManager->getFieldStorageDefinitions($entity_type_id) as $field_name => $storage) {
          if ($this->fieldUsable($storage, $definition)) {
            $fields[$owner . ':' . $field_name] = $this->fieldLabel($entity_type_id, $field_name, $storage) . ' (' . $field_name . ')';
          }
        }
        asort($fields);
        if ($fields) {
          $group = $owner === 'variation' ? (string) $this->t('Variation fields') : (string) $this->t('Product fields');
          $options[$group] = $fields;
        }
      }
      $options[AttributeRegistry::SOURCE_STATIC] = (string) $this->t('A fixed value');
    }
    return $options;
  }

  /**
   * Returns a field's label as editors named it.
   *
   * A configurable field's storage has no label of its own, only
   * "entity_type.field_name"; the label is on each bundle's field.
   */
  protected function fieldLabel(string $entity_type_id, string $field_name, FieldStorageDefinitionInterface $storage): string {
    foreach (array_keys($this->entityFieldManager->getFieldMap()[$entity_type_id][$field_name]['bundles'] ?? []) as $bundle) {
      $field = $this->entityFieldManager->getFieldDefinitions($entity_type_id, (string) $bundle)[$field_name] ?? NULL;
      if ($field !== NULL) {
        return (string) $field->getLabel();
      }
    }
    return (string) $storage->getLabel();
  }

  /**
   * Whether a field can feed an attribute.
   */
  protected function fieldUsable(FieldStorageDefinitionInterface $storage, AttributeDefinition $definition): bool {
    if (in_array($storage->getName(), self::UNUSABLE_FIELDS, TRUE)) {
      return FALSE;
    }
    $target = $storage->getType() === 'entity_reference' ? $storage->getSetting('target_type') : NULL;
    return ValueExtractor::supports($definition->kind, $storage->getType(), is_string($target) ? $target : NULL);
  }

  /**
   * Picks a sensible source for a new feed.
   *
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute.
   * @param array<string, mixed> $options
   *   The attribute's options.
   */
  protected function defaultSource(AttributeDefinition $definition, array $options): string {
    if ($definition->defaultSource !== NULL && $this->optionExists($options, $definition->defaultSource)) {
      return $definition->defaultSource;
    }
    if ($definition->name === 'condition') {
      return AttributeRegistry::SOURCE_STATIC;
    }
    // A brand field if there is one; otherwise the store's name, the brand
    // Google expects for products a shop makes itself. Shown on the form, so
    // the admin sees the choice before saving.
    if ($definition->name === 'brand') {
      return $this->matchingField($options, ['brand', 'manufacturer']) ?? 'computed:store_name';
    }
    // Variant axes: Commerce product attributes such as attribute_color.
    if (in_array($definition->name, ['color', 'size', 'material', 'pattern'], TRUE)) {
      return $this->matchingField($options, self::VARIANT_FIELD_WORDS[$definition->name]) ?? '';
    }
    // An image, file, media or link field, the variation's first. A text field
    // can hold an image URL, so it is offered, but it is never picked: the
    // first one is usually the SKU.
    if ($definition->kind === AttributeKind::Image) {
      foreach (['variation' => 'commerce_product_variation', 'product' => 'commerce_product'] as $owner => $entity_type_id) {
        $storages = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
        foreach ($options as $group) {
          if (is_array($group)) {
            foreach (array_keys($group) as $source) {
              $source = (string) $source;
              if (str_starts_with($source, $owner . ':') && isset($storages[substr($source, strlen($owner) + 1)]) && $this->holdsImages($storages[substr($source, strlen($owner) + 1)])) {
                return $source;
              }
            }
          }
        }
      }
    }
    return '';
  }

  /**
   * Whether a field holds images rather than text that might be a URL.
   */
  protected function holdsImages(FieldStorageDefinitionInterface $storage): bool {
    $type = $storage->getType();
    if ($type === 'entity_reference') {
      return in_array($storage->getSetting('target_type'), ['media', 'file'], TRUE);
    }
    return in_array($type, ['image', 'file', 'link'], TRUE);
  }

  /**
   * Finds a variation or product field whose name or label has a word.
   *
   * @param array<string, mixed> $options
   *   The grouped source options.
   * @param string[] $words
   *   Lower-case words to look for.
   *
   * @return string|null
   *   The source key, variation fields first, or NULL.
   */
  protected function matchingField(array $options, array $words): ?string {
    foreach (['variation', 'product'] as $owner) {
      foreach ($options as $group) {
        if (!is_array($group)) {
          continue;
        }
        foreach ($group as $source => $label) {
          $source = (string) $source;
          if (!str_starts_with($source, $owner . ':')) {
            continue;
          }
          $haystack = strtolower(substr($source, strlen($owner) + 1) . ' ' . $label);
          foreach ($words as $word) {
            if (str_contains($haystack, $word)) {
              return $source;
            }
          }
        }
      }
    }
    return NULL;
  }

  /**
   * Whether an option key exists in a grouped option list.
   *
   * @param array<string, mixed> $options
   *   The options.
   * @param string $key
   *   The key.
   */
  protected function optionExists(array $options, string $key): bool {
    foreach ($options as $option_key => $value) {
      if ((string) $option_key === $key || (is_array($value) && array_key_exists($key, $value))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns store options keyed by UUID.
   *
   * @return array<string, string>
   *   The options.
   */
  protected function storeOptions(): array {
    $storage = $this->entityTypeManager->getStorage('commerce_store');
    // Stores are few; the range only guards against a pathological site.
    $ids = $storage->getQuery()->accessCheck(TRUE)->sort('name')->range(0, 500)->execute();
    $options = [];
    foreach ($storage->loadMultiple($ids) as $store) {
      $options[(string) $store->uuid()] = (string) $store->label();
    }
    return $options;
  }

  /**
   * Returns product type options.
   *
   * @return array<string, string>
   *   The options.
   */
  protected function productTypeOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getStorage('commerce_product_type')->loadMultiple() as $type) {
      $options[(string) $type->id()] = (string) $type->label();
    }
    asort($options);
    return $options;
  }

  /**
   * Returns currency options.
   *
   * @return array<string, string>
   *   The options.
   */
  protected function currencyOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getStorage('commerce_currency')->loadMultiple() as $currency) {
      $options[(string) $currency->id()] = $currency->label() . ' (' . $currency->id() . ')';
    }
    return $options;
  }

}

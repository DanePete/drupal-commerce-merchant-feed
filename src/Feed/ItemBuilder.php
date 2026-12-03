<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\commerce\Context;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceInterface;
use Drupal\commerce_merchant_feed\Availability\AvailabilitySourceManager;
use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\Event\FeedItemEvent;
use Drupal\commerce_merchant_feed\Event\MerchantFeedEvents;
use Drupal\commerce_merchant_feed\Event\ShippingTimesEvent;
use Drupal\commerce_merchant_feed\Exception\FeedConfigurationException;
use Drupal\commerce_merchant_feed\Exception\PriceGuardException;
use Drupal\commerce_merchant_feed\Price\FeedPriceResolver;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\image\ImageStyleInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Turns product variations into validated feed items.
 *
 * Every step runs as the anonymous user: access, availability and prices are
 * what an anonymous visitor (and Google's crawler) sees on the landing page.
 */
class ItemBuilder {

  /**
   * Attributes every feed carries, whatever is mapped.
   */
  private const ALWAYS = [
    'id',
    'title',
    'description',
    'link',
    'image_link',
    'availability',
    'price',
    'sale_price',
    'min_handling_time',
    'max_handling_time',
  ];

  /**
   * Constructs the item builder.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\commerce_merchant_feed\Feed\ValueExtractor $valueExtractor
   *   The field value extractor.
   * @param \Drupal\commerce_merchant_feed\Feed\ItemValidator $validator
   *   The item validator.
   * @param \Drupal\commerce_merchant_feed\Price\FeedPriceResolver $priceResolver
   *   The guarded price resolver.
   * @param \Drupal\commerce_merchant_feed\Availability\AvailabilitySourceManager $availabilityManager
   *   The availability source plugin manager.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   The account switcher.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected LanguageManagerInterface $languageManager,
    protected ValueExtractor $valueExtractor,
    protected ItemValidator $validator,
    protected FeedPriceResolver $priceResolver,
    protected AvailabilitySourceManager $availabilityManager,
    protected EventDispatcherInterface $eventDispatcher,
    protected AccountSwitcherInterface $accountSwitcher,
    protected TimeInterface $time,
    protected RequestStack $requestStack,
  ) {}

  /**
   * Prepares what building items of one feed needs.
   *
   * @throws \Drupal\commerce_merchant_feed\Exception\FeedConfigurationException
   *   When the feed's store, language or availability source is missing.
   */
  public function prepare(MerchantFeedInterface $feed): BuildContext {
    $store = $feed->getStoreUuid() !== '' ? $this->entityRepository->loadEntityByUuid('commerce_store', $feed->getStoreUuid()) : NULL;
    if (!$store instanceof StoreInterface) {
      throw new FeedConfigurationException(sprintf('The store of merchant feed "%s" no longer exists.', $feed->id()));
    }
    $language = $this->languageManager->getLanguage($feed->getContentLanguage());
    if ($language === NULL) {
      throw new FeedConfigurationException(sprintf('The content language "%s" of merchant feed "%s" is not enabled.', $feed->getContentLanguage(), $feed->id()));
    }
    if (!$this->availabilityManager->hasDefinition($feed->getAvailabilityPluginId())) {
      throw new FeedConfigurationException(sprintf('The availability source "%s" of merchant feed "%s" is not available; is its module installed?', $feed->getAvailabilityPluginId(), $feed->id()));
    }
    $availability = $this->availabilityManager->createInstance($feed->getAvailabilityPluginId(), $feed->getAvailabilityConfiguration());
    assert($availability instanceof AvailabilitySourceInterface);

    $image_style = NULL;
    if ($feed->getImageStyle() && $this->entityTypeManager->hasDefinition('image_style')) {
      $image_style = $this->entityTypeManager->getStorage('image_style')->load($feed->getImageStyle());
      $image_style = $image_style instanceof ImageStyleInterface ? $image_style : NULL;
    }

    $store_country = $store->get('address')->isEmpty() ? $feed->getTargetCountry() : (string) $store->getAddress()->getCountryCode();
    $context = new FeedContext(
      feedId: (string) $feed->id(),
      title: (string) $feed->label(),
      description: $feed->getDescription(),
      siteUrl: $feed->getSiteUrl(),
      targetCountry: $feed->getTargetCountry(),
      storeCountry: $store_country,
      sellerName: $feed->getSellerName() !== '' ? $feed->getSellerName() : (string) $store->getName(),
      currencyCode: $feed->getCurrencyCode(),
      columns: $this->columns($feed),
    );

    return new BuildContext($feed, $store, $availability, $language, $context, $image_style, $this->cleanRequest($feed));
  }

  /**
   * Returns the attribute names a feed can fill, in column order.
   *
   * @return string[]
   *   The attribute names.
   */
  public function columns(MerchantFeedInterface $feed): array {
    $columns = [];
    foreach (array_keys(AttributeRegistry::all()) as $name) {
      if (in_array($name, self::ALWAYS, TRUE) || $feed->getAttributeSource($name) !== NULL || ($name === 'shipping' && $feed->getShippingSettings()['override'])) {
        $columns[] = $name;
      }
    }
    return $columns;
  }

  /**
   * Returns a request with nothing of the visitor who triggered the run.
   *
   * A run can happen in an admin's Batch request or at the end of whatever
   * page triggered cron. Items are built in this request instead, with an
   * empty session, no cookies and a neutral client address, so resolvers
   * that read the request see an anonymous visitor.
   */
  protected function cleanRequest(MerchantFeedInterface $feed): Request {
    // Same scheme, host and base path as the request that started the run,
    // so generated URLs and their relative forms do not change.
    $main = $this->requestStack->getMainRequest();
    $base = $main ? $main->getSchemeAndHttpHost() . $main->getBaseUrl() : ($feed->getSiteUrl() !== '' ? $feed->getSiteUrl() : 'http://localhost');
    $request = Request::create($base . '/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
    $request->setSession(new Session(new MockArraySessionStorage()));
    return $request;
  }

  /**
   * Builds one variation into an item, as an anonymous visitor.
   */
  public function build(ProductVariationInterface $variation, BuildContext $context): BuildResult {
    $this->requestStack->push($context->request ?? $this->cleanRequest($context->feed));
    $this->accountSwitcher->switchTo(new AnonymousUserSession());
    try {
      return $this->doBuild($variation, $context);
    }
    finally {
      $this->accountSwitcher->switchBack();
      $this->requestStack->pop();
    }
  }

  /**
   * Builds one variation; runs as the anonymous user.
   */
  protected function doBuild(ProductVariationInterface $variation, BuildContext $context): BuildResult {
    $feed = $context->feed;
    $langcode = $context->language->getId();
    $variation_id = (int) $variation->id();
    $sku = (string) $variation->getSku();

    $product = $variation->getProduct();
    if (!$product instanceof ProductInterface) {
      return $this->excluded($variation_id, 0, $sku, Issue::error('no_product', '', new TranslatableMarkup('The variation belongs to no product.')));
    }
    $product_id = (int) $product->id();
    if (!$variation->hasTranslation($langcode) || !$product->hasTranslation($langcode)) {
      return $this->excluded($variation_id, $product_id, $sku, Issue::error('not_translated', '', new TranslatableMarkup('The product has no @language translation, the feed language.', ['@language' => $context->language->getName()])));
    }
    $variation = $variation->getTranslation($langcode);
    $product = $product->getTranslation($langcode);

    if (!$variation->isPublished() || !$product->isPublished()) {
      return $this->excluded($variation_id, $product_id, $sku, Issue::error('unpublished', '', new TranslatableMarkup('The product or variation is unpublished in the feed language.')));
    }
    if (!in_array($context->store->id(), $product->getStoreIds(), FALSE)) {
      return $this->excluded($variation_id, $product_id, $sku, Issue::error('not_in_store', '', new TranslatableMarkup('The product is not sold in the feed store.')));
    }
    // Full runs select only these types; a saved product reaches the build
    // through the change sync without that filter.
    if ($feed->getProductTypes() && !in_array($product->bundle(), $feed->getProductTypes(), TRUE)) {
      return $this->excluded($variation_id, $product_id, $sku, Issue::error('not_in_feed_scope', '', new TranslatableMarkup('The product type @type is not one the feed covers.', ['@type' => $product->bundle()])));
    }
    // Both: access modules can hide one variation (wholesale or members
    // only) of a product everyone may view.
    if (!$product->access('view') || !$variation->access('view')) {
      return $this->excluded($variation_id, $product_id, $sku, Issue::error('access_denied', '', new TranslatableMarkup('Anonymous visitors cannot view the product, so Google could not verify its landing page.')));
    }

    $item = new FeedItem($variation_id, $product_id, $sku, $langcode);
    $item->set('id', $this->sourceFor($feed, 'id') === 'computed:variation_id' ? (string) $variation_id : $sku);
    $item->set('link', ValueExtractor::absolute($variation->toUrl('canonical', ['language' => $context->language])->toString(), $feed->getSiteUrl(), $this->valueExtractor->basePath()));

    foreach (AttributeRegistry::configurable() as $name => $definition) {
      if ($name === 'id') {
        continue;
      }
      $item->set($name, $this->value($definition, $feed, $variation, $product, $context));
    }
    // A product's first image doubles as the main image; repeat it only once.
    $images = $item->get('additional_image_link');
    if (is_array($images) && $item->has('image_link')) {
      $item->set('additional_image_link', array_values(array_diff($images, [$item->get('image_link')])));
    }
    $item->setVariantOptions($this->variantOptions($variation));

    $stock_context = new Context(new AnonymousUserSession(), $context->store, $this->time->getRequestTime(), ['commerce_merchant_feed' => $feed->id()]);
    $availability = $context->availability->getAvailability($variation, $stock_context);
    $item->set('availability', $availability);

    try {
      $prices = $this->priceResolver->resolve($variation, $feed, $context->store);
      $item->setPrices($prices->price, $prices->salePrice);
    }
    catch (PriceGuardException $e) {
      return $this->excluded($variation_id, $product_id, $sku, Issue::error($e->issueCode, 'price', $e->reason));
    }

    $this->applyShipping($item, $variation, $availability, $context);

    $event = new FeedItemEvent($feed, $variation, $item);
    $this->eventDispatcher->dispatch($event, MerchantFeedEvents::ITEM_ALTER);
    if ($event->isExcluded()) {
      // The subscriber's reason is stored as an argument of a fixed message,
      // so the report escapes it even if it was built from product data.
      $reason = $event->getExclusionReason();
      return $this->excluded($variation_id, $product_id, $sku, Issue::error('excluded', '', $reason !== NULL
        ? new TranslatableMarkup('Excluded by a module: @reason', ['@reason' => (string) $reason])
        : new TranslatableMarkup('Excluded by a module.')));
    }

    $issues = array_merge($prices->issues, $this->validator->validate($item, $this->sourceFor($feed, 'identifier_exists') === 'computed:auto', $this->time->getRequestTime()));
    foreach ($issues as $issue) {
      if ($issue->severity === IssueSeverity::Error) {
        return new BuildResult($variation_id, $product_id, $sku, NULL, $issues);
      }
    }
    return new BuildResult($variation_id, $product_id, $sku, $item, $issues);
  }

  /**
   * Returns the configured source of an attribute, or its default for IDs.
   */
  protected function sourceFor(MerchantFeedInterface $feed, string $attribute): ?string {
    $source = $feed->getAttributeSource($attribute)['source'] ?? NULL;
    if ($source === NULL && $attribute === 'id') {
      return 'computed:sku';
    }
    return $source;
  }

  /**
   * Resolves the raw value of one mapped attribute.
   */
  protected function value(AttributeDefinition $definition, MerchantFeedInterface $feed, ProductVariationInterface $variation, ProductInterface $product, BuildContext $context): mixed {
    $entry = $feed->getAttributeSource($definition->name);
    if ($entry === NULL) {
      return NULL;
    }
    $source = $entry['source'];

    if ($source === AttributeRegistry::SOURCE_STATIC) {
      return $this->staticValue($definition, (string) ($entry['value'] ?? ''));
    }
    if ($source === 'computed:product') {
      return count($product->getVariationIds()) > 1 ? 'product-' . $product->id() : NULL;
    }
    if ($source === 'computed:store_name') {
      // Google: where the manufacturer is also the merchant, the store's
      // name is the brand.
      return (string) $context->store->getName();
    }
    if ($source === 'computed:product_bundle') {
      $type = $this->entityTypeManager->getStorage('commerce_product_type')->load($product->bundle());
      return $type ? (string) $type->label() : NULL;
    }
    if (str_starts_with($source, 'computed:')) {
      // computed:auto is applied by the validator once GTIN and MPN are final.
      return NULL;
    }

    [$owner, $field_name] = explode(':', $source, 2) + ['', ''];
    $entity = match ($owner) {
      'variation' => $variation,
      'product' => $product,
      default => NULL,
    };
    if (!$entity instanceof FieldableEntityInterface || $field_name === '') {
      return NULL;
    }
    $values = $this->valueExtractor->extract($entity, $field_name, $definition, $feed->getSiteUrl(), $context->imageStyle);
    if ($definition->kind === AttributeKind::Images) {
      return $values;
    }
    return $values[0] ?? NULL;
  }

  /**
   * Converts a fixed value typed into the feed form to the attribute's shape.
   */
  protected function staticValue(AttributeDefinition $definition, string $value): mixed {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }
    return match ($definition->kind) {
      AttributeKind::Boolean => in_array(strtolower($value), ['yes', 'true', '1'], TRUE),
      AttributeKind::Images => array_values(array_filter(array_map('trim', explode(',', $value)))),
      AttributeKind::Weight => $this->parseWeight($value),
      AttributeKind::Date => is_numeric($value) ? (int) $value : (strtotime($value) ?: NULL),
      default => $value,
    };
  }

  /**
   * Parses a fixed weight such as "1.5 kg".
   *
   * @return array{value: string, unit: string}|null
   *   The weight, or NULL when the text is not a number and a Google unit.
   */
  protected function parseWeight(string $value): ?array {
    if (!preg_match('/^(\d+(?:\.\d+)?)\s*(lb|oz|g|kg)$/', $value, $matches)) {
      return NULL;
    }
    return ['value' => $matches[1], 'unit' => $matches[2]];
  }

  /**
   * Returns the variation's selected attribute options, label => value.
   *
   * @return array<string, string>
   *   The options.
   */
  protected function variantOptions(ProductVariationInterface $variation): array {
    $options = [];
    foreach ($variation->getAttributeValues() as $field_name => $attribute_value) {
      $attribute_value = $this->entityRepository->getTranslationFromContext($attribute_value, $variation->language()->getId());
      $label = (string) $variation->getFieldDefinition($field_name)?->getLabel();
      $options[$label !== '' ? $label : $field_name] = (string) $attribute_value->label();
    }
    return $options;
  }

  /**
   * Adds handling times and the optional shipping override.
   */
  protected function applyShipping(FeedItem $item, ProductVariationInterface $variation, string $availability, BuildContext $context): void {
    $settings = $context->feed->getShippingSettings();
    $event = new ShippingTimesEvent(
      $context->feed,
      $variation,
      $availability,
      $settings['handling_min'],
      $settings['handling_max'],
      $settings['transit_min'],
      $settings['transit_max'],
    );
    $this->eventDispatcher->dispatch($event, MerchantFeedEvents::SHIPPING_TIMES);

    $max_handling = $event->getMaxHandlingTime();
    // Google accepts a minimum only together with a maximum.
    $min_handling = $max_handling !== NULL ? $event->getMinHandlingTime() : NULL;
    $item->set('min_handling_time', $min_handling);
    $item->set('max_handling_time', $max_handling);

    if (!$settings['override'] || !is_numeric($settings['override_price'])) {
      return;
    }
    $rate = [
      'country' => $context->feed->getTargetCountry(),
      'service' => $settings['override_service'] !== '' ? $settings['override_service'] : NULL,
      'price' => new Price((string) $settings['override_price'], $context->feed->getCurrencyCode()),
      'min_handling_time' => $min_handling,
      'max_handling_time' => $max_handling,
      'min_transit_time' => NULL,
      'max_transit_time' => NULL,
    ];
    // Shipping speeds need both maximums; a lone transit time is not sent.
    $max_transit = $event->getMaxTransitTime();
    if ($max_transit !== NULL && $max_handling !== NULL) {
      $rate['min_transit_time'] = $event->getMinTransitTime();
      $rate['max_transit_time'] = $max_transit;
    }
    $item->set('shipping', [$rate]);
  }

  /**
   * Returns a result for an excluded variation.
   */
  protected function excluded(int $variation_id, int $product_id, string $sku, Issue $issue): BuildResult {
    return new BuildResult($variation_id, $product_id, $sku, NULL, [$issue]);
  }

}

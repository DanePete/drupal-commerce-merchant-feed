<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Feed;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\media\MediaInterface;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Reads raw attribute values out of entity fields.
 *
 * Values come back in the PHP shape of the attribute kind but are not yet
 * validated or length-checked; the item builder does that.
 */
class ValueExtractor {

  /**
   * Field types whose values are HTML.
   */
  public const FORMATTED_TEXT_TYPES = ['text', 'text_long', 'text_with_summary'];

  /**
   * Field types each attribute kind accepts.
   */
  public const FIELD_TYPES = [
    'text' => [
      'string',
      'string_long',
      'text',
      'text_long',
      'text_with_summary',
      'list_string',
      'list_integer',
      'list_float',
      'entity_reference',
      'integer',
      'decimal',
      'float',
      'email',
      'telephone',
    ],
    'enum' => ['list_string', 'string', 'entity_reference'],
    'image' => ['image', 'file', 'entity_reference', 'link', 'string'],
    'images' => ['image', 'file', 'entity_reference', 'link', 'string'],
    'boolean' => ['boolean', 'list_string', 'list_integer', 'string', 'integer'],
    'weight' => ['physical_measurement'],
    'date' => ['datetime', 'daterange', 'timestamp', 'created', 'changed'],
    'gtin' => ['string', 'list_string'],
  ];

  /**
   * Constructs the extractor.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   The file URL generator.
   * @param \Symfony\Component\HttpFoundation\RequestStack|null $requestStack
   *   The request stack, for the base path generated URLs start with.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected ?RequestStack $requestStack = NULL,
  ) {}

  /**
   * Whether a field type can feed an attribute kind.
   */
  public static function supports(AttributeKind $kind, string $field_type, ?string $target_type = NULL): bool {
    if (!in_array($field_type, self::FIELD_TYPES[$kind->value] ?? [], TRUE)) {
      return FALSE;
    }
    // Only media references can yield an image.
    if (in_array($kind, [AttributeKind::Image, AttributeKind::Images], TRUE) && $field_type === 'entity_reference') {
      return $target_type === 'media';
    }
    return TRUE;
  }

  /**
   * Extracts the values of one field.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The variation or product, already in the feed language.
   * @param string $field_name
   *   The field name.
   * @param \Drupal\commerce_merchant_feed\Feed\AttributeDefinition $definition
   *   The attribute being filled.
   * @param string $site_url
   *   The site origin for root-relative URLs.
   * @param \Drupal\image\ImageStyleInterface|null $image_style
   *   The image style for image links, if any.
   *
   * @return list<mixed>
   *   The raw values, one per field item that produced one.
   */
  public function extract(FieldableEntityInterface $entity, string $field_name, AttributeDefinition $definition, string $site_url, ?ImageStyleInterface $image_style = NULL): array {
    if (!$entity->hasField($field_name)) {
      return [];
    }
    $field = $entity->get($field_name);
    $field_type = $field->getFieldDefinition()->getType();
    $langcode = $entity->language()->getId();
    $values = [];
    foreach ($field as $item) {
      if ($item->isEmpty()) {
        continue;
      }
      $value = match ($definition->kind) {
        AttributeKind::Image, AttributeKind::Images => $this->imageUrl($item, $field_type, $site_url, $image_style),
        AttributeKind::Weight => $this->weight($item),
        AttributeKind::Date => $this->timestamp($item, $field_type),
        AttributeKind::Boolean => $this->boolean($item, $field_type),
        default => $this->text($item, $field_type, $definition, $langcode),
      };
      if ($value !== NULL && $value !== '') {
        $values[] = $value;
      }
    }
    return $values;
  }

  /**
   * Makes a generated URL absolute against the configured site origin.
   *
   * URLs are generated root-relative and prefixed with the feed's origin, so
   * cron and Drush (which have no real request host) still write the public
   * address. URLs that are already absolute, such as CDN file URLs, are kept.
   *
   * A site URL may end in the subdirectory Drupal is installed in. A web
   * request generates paths that already start with it, Drush without --uri
   * generates them without. When the caller knows the base path the URL was
   * generated with (the main request's), that is replaced by the site URL;
   * guessing from the path alone would cut "/shop" off an alias such as
   * "/shop/anvil" on a site installed in /shop. Without it, the subdirectory
   * is added only when missing and never twice.
   *
   * @param string $url
   *   The generated URL.
   * @param string $site_url
   *   The feed's site URL.
   * @param string|null $base_path
   *   The base path the URL was generated with ("" at the web root), or NULL
   *   when unknown.
   */
  public static function absolute(string $url, string $site_url, ?string $base_path = NULL): string {
    if (str_starts_with($url, '//')) {
      return 'https:' . $url;
    }
    if (str_starts_with($url, '/') && $base_path !== NULL) {
      $base_path = rtrim($base_path, '/');
      if ($base_path !== '' && ($url === $base_path || str_starts_with($url, $base_path . '/'))) {
        $url = substr($url, strlen($base_path));
      }
      return rtrim($site_url, '/') . ($url !== '' ? $url : '/');
    }
    if (str_starts_with($url, '/')) {
      $site_url = rtrim($site_url, '/');
      $base_path = rtrim((string) parse_url($site_url, PHP_URL_PATH), '/');
      if ($base_path !== '' && ($url === $base_path || str_starts_with($url, $base_path . '/'))) {
        return substr($site_url, 0, -strlen($base_path)) . $url;
      }
      return $site_url . $url;
    }
    return $url;
  }

  /**
   * Returns the absolute image URL a field item points at.
   */
  protected function imageUrl(FieldItemInterface $item, string $field_type, string $site_url, ?ImageStyleInterface $image_style): ?string {
    $uri = NULL;
    if (in_array($field_type, ['image', 'file'], TRUE)) {
      $file = $item->entity ?? NULL;
      if ($file instanceof FileInterface && str_starts_with((string) $file->getMimeType(), 'image/')) {
        $uri = $file->getFileUri();
      }
    }
    elseif ($field_type === 'entity_reference') {
      $media = $item->entity ?? NULL;
      if ($media instanceof MediaInterface) {
        $source_value = $media->getSource()->getSourceFieldValue($media);
        $file = is_numeric($source_value) ? $this->entityTypeManager->getStorage('file')->load($source_value) : NULL;
        if ($file instanceof FileInterface && str_starts_with((string) $file->getMimeType(), 'image/')) {
          $uri = $file->getFileUri();
        }
      }
    }
    else {
      $raw = (string) ($field_type === 'link' ? ($item->get('uri')->getValue() ?? '') : ($item->get('value')->getValue() ?? ''));
      return preg_match('#^https?://#i', $raw) ? $raw : NULL;
    }

    if ($uri === NULL) {
      return NULL;
    }
    if ($image_style !== NULL && $image_style->supportsUri($uri)) {
      $url = $this->fileUrlGenerator->transformRelative($image_style->buildUrl($uri));
    }
    else {
      $url = $this->fileUrlGenerator->generateString($uri);
    }
    return self::absolute($url, $site_url, $this->basePath());
  }

  /**
   * Returns the base path URLs are generated with, if a request says so.
   *
   * File URLs and links take it from the main request: the visitor's in a
   * web request, the --uri path (or none) under Drush.
   */
  public function basePath(): ?string {
    return $this->requestStack?->getMainRequest()?->getBasePath();
  }

  /**
   * Returns a weight value array from a physical measurement item.
   *
   * Units Google does not accept are converted: mg to g and carats to g.
   *
   * @return array{value: string, unit: string}|null
   *   The weight.
   */
  protected function weight(FieldItemInterface $item): ?array {
    $number = $item->get('number')->getValue();
    $unit = (string) $item->get('unit')->getValue();
    if (!is_numeric($number)) {
      return NULL;
    }
    $number = (string) $number;
    if ($unit === 'mg') {
      $number = bcdiv($number, '1000', 6);
      $unit = 'g';
    }
    elseif ($unit === 'ct') {
      $number = bcmul($number, '0.2', 6);
      $unit = 'g';
    }
    if (!in_array($unit, ['lb', 'oz', 'g', 'kg'], TRUE)) {
      return NULL;
    }
    if (str_contains($number, '.')) {
      $number = rtrim(rtrim($number, '0'), '.');
    }
    return ['value' => $number, 'unit' => $unit];
  }

  /**
   * Returns a Unix timestamp from a date or timestamp item.
   */
  protected function timestamp(FieldItemInterface $item, string $field_type): ?int {
    $value = $item->get('value')->getValue();
    if (in_array($field_type, ['timestamp', 'created', 'changed'], TRUE)) {
      return is_numeric($value) ? (int) $value : NULL;
    }
    if (!is_string($value) || $value === '') {
      return NULL;
    }
    // Datetime fields store UTC, either "Y-m-d\TH:i:s" or "Y-m-d".
    $date = \DateTimeImmutable::createFromFormat(strlen($value) === 10 ? '!Y-m-d' : 'Y-m-d\TH:i:s', $value, new \DateTimeZone('UTC'));
    return $date ? $date->getTimestamp() : NULL;
  }

  /**
   * Returns a flag from a boolean, number or text item.
   */
  protected function boolean(FieldItemInterface $item, string $field_type): ?bool {
    $value = $item->get('value')->getValue();
    if ($field_type === 'boolean' || $field_type === 'integer' || $field_type === 'list_integer') {
      return (bool) $value;
    }
    $value = strtolower(trim((string) $value));
    return match ($value) {
      'yes', 'true', '1', 'y' => TRUE,
      'no', 'false', '0', 'n' => FALSE,
      default => NULL,
    };
  }

  /**
   * Returns a text value.
   */
  protected function text(FieldItemInterface $item, string $field_type, AttributeDefinition $definition, string $langcode): ?string {
    if ($field_type === 'entity_reference') {
      $entity = $item->entity ?? NULL;
      if (!$entity instanceof EntityInterface) {
        return NULL;
      }
      if ($entity instanceof ContentEntityInterface) {
        $entity = $this->entityRepository->getTranslationFromContext($entity, $langcode);
      }
      if ($definition->hierarchical && $entity instanceof TermInterface) {
        return $this->termPath($entity, $langcode);
      }
      return (string) $entity->label();
    }
    $value = $item->get('value')->getValue();
    if ($value === NULL || !is_scalar($value)) {
      return NULL;
    }
    $value = (string) $value;
    // Formatted text is HTML; plain text fields are taken literally, so a
    // title such as "Ratio <2:1>" keeps its brackets.
    if (in_array($field_type, self::FORMATTED_TEXT_TYPES, TRUE)) {
      return ItemValidator::htmlToText($value);
    }
    // Enum attributes compare stored keys; text shows the allowed label.
    if (str_starts_with($field_type, 'list_') && $definition->kind === AttributeKind::Text) {
      $allowed = $item->getFieldDefinition()->getFieldStorageDefinition()->getSetting('allowed_values');
      if (is_array($allowed) && isset($allowed[$value])) {
        return (string) $allowed[$value];
      }
    }
    return $value;
  }

  /**
   * Returns "Root > Parent > Term" for a taxonomy term.
   */
  protected function termPath(TermInterface $term, string $langcode): string {
    /** @var \Drupal\taxonomy\TermStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $names = [];
    foreach (array_reverse($storage->loadAllParents($term->id())) as $ancestor) {
      $ancestor = $this->entityRepository->getTranslationFromContext($ancestor, $langcode);
      $names[] = (string) $ancestor->label();
    }
    return $names ? implode(' > ', $names) : (string) $term->label();
  }

}

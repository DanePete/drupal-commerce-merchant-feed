<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Controller;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Serves a generated feed file at its stable URL.
 *
 * The response streams the file the last completed run published, so a run
 * in progress never affects what is served. It supports conditional requests
 * (If-Modified-Since), and is kept out of search indexes and shared caches.
 */
final class FeedFileController implements ContainerInjectionInterface {

  /**
   * Constructs the controller.
   *
   * @param \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager $formatManager
   *   The format plugin manager.
   */
  public function __construct(protected FeedFormatManager $formatManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('plugin.manager.commerce_merchant_feed.format'));
  }

  /**
   * Streams the file.
   */
  public function download(MerchantFeedInterface $commerce_merchant_feed, string $filename, Request $request): Response {
    $format_id = $this->formatManager->getIdByFilename($filename);
    $uri = $commerce_merchant_feed->getFileDirectory() . '/' . $filename;
    $protected = $commerce_merchant_feed->getAccessKeyId() !== NULL;
    $headers = [
      'X-Robots-Tag' => 'noindex, nofollow',
      // Revalidate on every fetch (Last-Modified makes that cheap). The value
      // must differ from Drupal's defaults, or FinishResponseSubscriber drops
      // Last-Modified.
      'Cache-Control' => ($protected ? 'private' : 'public') . ', no-cache, must-revalidate',
    ];
    if ($format_id === NULL || !is_file($uri)) {
      // A plain Response is never stored by the page cache, so the 404 does
      // not outlive the first generation.
      return new Response('This feed has not been generated yet.', Response::HTTP_NOT_FOUND, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store',
      ] + $headers);
    }
    $definition = $this->formatManager->getDefinition($format_id);
    // Public unless token-protected; no ETag, which would hash the whole file
    // on every request.
    $response = new BinaryFileResponse($uri, Response::HTTP_OK, $headers + [
      'Content-Type' => $definition['mimeType'],
    ], !$protected, NULL, FALSE, TRUE);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $commerce_merchant_feed->id() . '-' . $filename);
    $response->isNotModified($request);
    return $response;
  }

}

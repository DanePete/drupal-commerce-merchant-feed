<?php

declare(strict_types=1);

namespace Drupal\commerce_merchant_feed\Access;

use Drupal\commerce_merchant_feed\Entity\MerchantFeedInterface;
use Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\key\KeyRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides who may download a feed file.
 *
 * Feeds are fetched by Google and OpenAI, which cannot log in, so the check is
 * either "public" or "knows the token". The token travels as ?token= (what
 * Merchant Center's scheduled fetch can send) or as a Bearer header. Failed
 * guesses are flood-limited per client IP.
 */
final class FeedFileAccessCheck implements AccessInterface {

  /**
   * The flood event for wrong tokens.
   */
  public const FLOOD_EVENT = 'commerce_merchant_feed.token';

  /**
   * Wrong tokens allowed per IP and hour before every attempt is refused.
   */
  public const FLOOD_THRESHOLD = 20;

  /**
   * Constructs the access check.
   *
   * @param \Drupal\commerce_merchant_feed\FeedFormat\FeedFormatManager $formatManager
   *   The format plugin manager.
   * @param \Drupal\key\KeyRepositoryInterface $keyRepository
   *   The key repository.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood service.
   */
  public function __construct(
    protected FeedFormatManager $formatManager,
    protected KeyRepositoryInterface $keyRepository,
    protected FloodInterface $flood,
  ) {}

  /**
   * Checks access to a feed file.
   *
   * The feed is read from the route match rather than a typed argument, so
   * the check never fails with a type error if a route does not upcast it.
   */
  public function access(RouteMatchInterface $route_match, Request $request, AccountInterface $account): AccessResultInterface {
    $feed = $route_match->getParameter('commerce_merchant_feed');
    $filename = (string) $route_match->getParameter('filename');
    if (!$feed instanceof MerchantFeedInterface) {
      return AccessResult::forbidden()->setCacheMaxAge(0);
    }
    $format_id = $this->formatManager->getIdByFilename($filename);
    if ($format_id === NULL || !in_array($format_id, $feed->getFormats(), TRUE)) {
      return AccessResult::forbidden('This feed does not publish that file.')->addCacheableDependency($feed);
    }
    if ($account->hasPermission('administer commerce_merchant_feed')) {
      return AccessResult::allowed()->cachePerPermissions()->addCacheableDependency($feed);
    }
    if (!$feed->status()) {
      return AccessResult::forbidden('The feed is disabled.')->cachePerPermissions()->addCacheableDependency($feed);
    }
    $key_id = $feed->getAccessKeyId();
    if ($key_id === NULL) {
      // Deliberately public: the feed holds only what any visitor sees.
      return AccessResult::allowed()->cachePerPermissions()->addCacheableDependency($feed);
    }

    // Token checks are never cached: the answer depends on a secret.
    $result = AccessResult::forbidden('A valid feed token is required.')->setCacheMaxAge(0);
    $key = $this->keyRepository->getKey($key_id);
    $expected = $key ? (string) $key->getKeyValue() : '';
    if ($expected === '') {
      return $result;
    }
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_THRESHOLD)) {
      return AccessResult::forbidden('Too many wrong feed tokens from this address; try again later.')->setCacheMaxAge(0);
    }
    $given = self::givenToken($request);
    if ($given !== '' && hash_equals($expected, $given)) {
      return AccessResult::allowed()->setCacheMaxAge(0);
    }
    if ($given !== '') {
      $this->flood->register(self::FLOOD_EVENT);
    }
    return $result;
  }

  /**
   * Returns the token a request carries.
   *
   * As the password of HTTP Basic authentication (Merchant Center's
   * scheduled fetch takes a username and password, which keeps the token
   * out of URLs and so out of access logs), as a Bearer token, or as the
   * "token" query parameter.
   */
  public static function givenToken(Request $request): string {
    $authorization = (string) $request->headers->get('Authorization', '');
    if (preg_match('/^Basic\s+(\S+)$/i', $authorization, $matches)) {
      $credentials = base64_decode($matches[1], TRUE);
      if (is_string($credentials) && str_contains($credentials, ':')) {
        return explode(':', $credentials, 2)[1];
      }
    }
    if (preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches)) {
      return $matches[1];
    }
    return (string) $request->query->get('token', '');
  }

}

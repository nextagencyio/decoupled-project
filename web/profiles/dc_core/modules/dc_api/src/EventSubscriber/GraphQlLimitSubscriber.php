<?php

namespace Drupal\dc_api\EventSubscriber;

use Drupal\Core\Site\Settings;
use Drupal\dc_api\GraphQlQueryLimits;
use GraphQL\Server\OperationParams;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses oversized GraphQL queries before they are parsed.
 *
 * A site that needs more can raise any limit in settings.php:
 * @code
 * $settings['dc_api_graphql_limits'] = ['tokens' => 80000];
 * @endcode
 */
class GraphQlLimitSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a GraphQlLimitSubscriber.
   */
  public function __construct(
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Right after routing (32), which has read the request into operations
    // but not parsed any query. Going by route, not path, leaves no
    // alternative spelling of the URL that skips the check.
    return [KernelEvents::REQUEST => ['onRequest', 31]];
  }

  /**
   * Checks GraphQL requests against the limits.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!$request->attributes->has('_graphql')) {
      return;
    }
    $limits = Settings::get('dc_api_graphql_limits', []) + GraphQlQueryLimits::DEFAULTS;
    $checker = new GraphQlQueryLimits($limits);
    $operations = $request->attributes->get('operations');
    $operations = is_array($operations) ? $operations : [$operations];
    $exceeded = count($operations) > $limits['operations'] ? 'operations' : NULL;
    foreach ($operations as $operation) {
      if ($exceeded) {
        break;
      }
      if ($operation instanceof OperationParams && is_string($operation->query)) {
        $exceeded = $checker->check($operation->query);
      }
    }
    if (!$exceeded) {
      return;
    }

    $this->logger->warning('Refused a GraphQL request from @ip: over the @limit limit of @max.', [
      '@ip' => $request->headers->get('Fly-Client-IP') ?: $request->getClientIp(),
      '@limit' => $exceeded,
      '@max' => $limits[$exceeded],
    ]);
    $message = sprintf('GraphQL query is too large: over the %s limit of %d.', $exceeded, $limits[$exceeded]);
    $event->setResponse(new JsonResponse(['errors' => [['message' => $message]]], 400, ['Cache-Control' => 'no-store']));
  }

}

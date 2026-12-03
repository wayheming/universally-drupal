<?php

declare(strict_types=1);

namespace Drupal\universally_drupal\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\universally_drupal\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Handles authenticated polling from the Drupal administration form.
 */
final class ConnectionStatus extends ControllerBase {

  /**
   * Constructs the status controller with the Drupal connection service.
   *
   * @param \Drupal\universally_drupal\Connection $connection
   *   OAuth connection and installation state.
   */
  public function __construct(private readonly Connection $connection) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('universally_drupal.connection'));
  }

  /**
   * Advances only this administrator's pending authorization.
   */
  public function poll(Request $request): JsonResponse {
    $status = $this->connection->poll(strtolower($request->getHost()));
    $pending = $this->connection->pending();
    return new JsonResponse([
      'status' => $status,
      'retry_after' => max(1, ($pending['next_poll'] ?? time() + 5) - time()),
    ], 200, ['Cache-Control' => 'no-store']);
  }

}

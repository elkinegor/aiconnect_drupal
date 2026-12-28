<?php

namespace Drupal\aiconnect\Controller;

use Drupal\aiconnect\Mcp\ContentTools;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A stateless MCP server over HTTP, which answers each JSON-RPC message with JSON.
 *
 * The route answers anyone and keeps no rate limit, as the WordPress plugin's
 * does, since only the host knows which header carries the visitor's address:
 * a site that wants one sets it at the host, on /aiconnect/mcp.
 */
final class McpController implements ContainerInjectionInterface {

  /**
   * The protocol versions this server speaks, newest first.
   */
  public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

  public function __construct(
    private readonly ContentTools $tools,
    private readonly ModuleExtensionList $modules,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('aiconnect.content_tools'), $container->get('extension.list.module'));
  }

  /**
   * Answers one JSON-RPC message.
   */
  public function handle(Request $request): Response {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['error' => 'Method not allowed'], 405, ['Allow' => 'POST']);
    }
    $message = json_decode($request->getContent(), TRUE);
    if (!is_array($message) || ($message['jsonrpc'] ?? NULL) !== '2.0' || !is_string($message['method'] ?? NULL)) {
      return self::error(NULL, -32600, 'Invalid request', 400);
    }
    // A notification, such as notifications/initialized, expects no answer.
    if (!array_key_exists('id', $message)) {
      return new Response('', 202);
    }
    $params = is_array($message['params'] ?? NULL) ? $message['params'] : [];
    return match ($message['method']) {
      'initialize' => self::result($message['id'], $this->initialize($params)),
      'ping' => self::result($message['id'], new \stdClass()),
      'tools/list' => self::result($message['id'], ['tools' => $this->tools->definitions()]),
      'tools/call' => self::result($message['id'], $this->tools->call(
        is_string($params['name'] ?? NULL) ? $params['name'] : '',
        is_array($params['arguments'] ?? NULL) ? $params['arguments'] : [],
      )),
      default => self::error($message['id'], -32601, 'Method not found', 200),
    };
  }

  /**
   * The answer to initialize.
   */
  private function initialize(array $params): array {
    $asked = $params['protocolVersion'] ?? '';
    return [
      'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, TRUE) ? $asked : self::PROTOCOL_VERSIONS[0],
      'capabilities' => ['tools' => new \stdClass()],
      'serverInfo' => [
        'name' => 'aiconnect-drupal',
        'version' => $this->modules->getExtensionInfo('aiconnect')['version'] ?? 'dev',
      ],
    ];
  }

  private static function result(mixed $id, mixed $result): JsonResponse {
    return self::json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200);
  }

  private static function error(mixed $id, int $code, string $message, int $status): JsonResponse {
    return self::json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
  }

  private static function json(array $body, int $status): JsonResponse {
    $response = new JsonResponse($body, $status);
    $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

}

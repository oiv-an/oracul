<?php

declare(strict_types=1);

namespace App\Mcp;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stateless Streamable HTTP MCP server: single endpoint POST /mcp, plain JSON responses, no sessions, no SSE.
 * Supports protocol 2026-07-28 (`server/discover`) and older `initialize` revisions (`2025-11-25`, `2025-06-18`, `2025-03-26`).
 *
 * Auth: `Authorization: Bearer <key>`. The server stores only the SHA-256 of the key (env MCP_KEY_SHA256).
 * An empty or malformed hash disables the endpoint completely. Three wrong keys block the IP address (McpGuard).
 */
final class McpServer
{
    private const MODERN = '2026-07-28';
    private const LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const META = 'io.modelcontextprotocol/';
    private const MAX_BODY = 1_000_000;

    private const E_PARSE = -32700;
    private const E_REQUEST = -32600;
    private const E_METHOD = -32601;
    private const E_PARAMS = -32602;
    private const E_HEADER = -32020;
    private const E_VERSION = -32022;

    /** @param iterable<McpToolset> $toolsets */
    public function __construct(
        #[AutowireIterator(McpToolset::TAG)]
        private readonly iterable $toolsets,
        private readonly LoggerInterface $logger,
        private readonly McpGuard $guard,
    ) {}

    public function handle(Request $request): Response
    {
        $response = $this->process($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function process(Request $request): Response
    {
        // DNS rebinding protection: browsers send Origin; only the instance's own origin is accepted.
        $origin = (string) $request->headers->get('Origin', '');
        if ($origin !== '') {
            $host = strtolower($request->getSchemeAndHttpHost());
            if (strtolower($origin) !== $host) {
                return $this->error(null, self::E_REQUEST, 'Forbidden origin', 403);
            }
        }
        $ip = (string) $request->getClientIp();
        $authorized = $this->authorized($request);
        if (!$authorized && $request->headers->get('Authorization', '') !== '') {
            $this->guard->fail($ip);
        }
        if ($this->guard->isBlocked($ip)) {
            return $this->blocked($ip);
        }
        if ($authorized) {
            $this->guard->success($ip);
        } else {
            usleep(300000);
            $response = $this->error(null, self::E_REQUEST, 'Unauthorized', 401);
            $response->headers->set('WWW-Authenticate', 'Bearer');

            return $response;
        }
        if (!$request->isMethod('POST')) {
            return new Response('', 405, ['Allow' => 'POST']);
        }

        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            return $this->error(null, self::E_REQUEST, 'Request body is too large', 413);
        }
        $msg = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->error(null, self::E_PARSE, 'Invalid JSON', 400);
        }
        if (!is_array($msg) || array_is_list($msg) || ($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($msg['method'] ?? null)) {
            return $this->error(null, self::E_REQUEST, 'Expected a single JSON-RPC 2.0 request', 400);
        }
        if (!array_key_exists('id', $msg)) {
            return new Response('', 202);
        }
        $id = $msg['id'];
        if (!is_string($id) && !is_int($id)) {
            return $this->error(null, self::E_REQUEST, 'id must be a string or an integer', 400);
        }
        $method = $msg['method'];
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

        $header = $request->headers->get('MCP-Protocol-Version');
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $bodyVersion = $meta[self::META . 'protocolVersion'] ?? null;
        $modern = $bodyVersion !== null || $header === self::MODERN;

        if ($modern) {
            if ($header === null || $header !== $bodyVersion) {
                return $this->error($id, self::E_HEADER, 'MCP-Protocol-Version header must match _meta protocolVersion', 400);
            }
            if ($header !== self::MODERN) {
                return $this->unsupported($id, $header);
            }
            if ($request->headers->get('Mcp-Method') !== $method) {
                return $this->error($id, self::E_HEADER, 'Mcp-Method header must match the method', 400);
            }
            if ($method === 'tools/call' && $request->headers->get('Mcp-Name') !== ($params['name'] ?? null)) {
                return $this->error($id, self::E_HEADER, 'Mcp-Name header must match params.name', 400);
            }
        } elseif ($method !== 'initialize' && $header !== null && !in_array($header, self::LEGACY, true)) {
            return $this->unsupported($id, $header);
        }

        return match (true) {
            $modern && $method === 'server/discover' => $this->result($id, [
                'supportedVersions' => [self::MODERN, ...self::LEGACY],
                'capabilities' => ['tools' => new \stdClass()],
                'instructions' => $this->instructions(),
                'ttlMs' => 300000,
                'cacheScope' => 'private',
            ], true),
            !$modern && $method === 'initialize' => $this->result($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::LEGACY, true) ? $params['protocolVersion'] : self::LEGACY[0],
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => $this->serverInfo(),
                'instructions' => $this->instructions(),
            ], false),
            !$modern && $method === 'ping' => $this->result($id, [], false),
            $method === 'tools/list' => $this->result(
                $id,
                ['tools' => $this->toolList()] + ($modern ? ['ttlMs' => 300000, 'cacheScope' => 'private'] : []),
                $modern,
            ),
            $method === 'tools/call' => $this->callTool($id, $params, $modern),
            default => $this->error($id, self::E_METHOD, 'Method not found', $modern ? 404 : 200),
        };
    }

    private function blocked(string $ip): JsonResponse
    {
        return $this->error(null, self::E_REQUEST, $this->guard->isBanned($ip)
            ? 'This IP address is permanently blocked because of wrong keys'
            : 'Too many wrong keys, this IP address is blocked for 24 hours; one more wrong key blocks it permanently', 403);
    }

    private function authorized(Request $request): bool
    {
        $expected = strtolower(trim((string) ($_ENV['MCP_KEY_SHA256'] ?? $_SERVER['MCP_KEY_SHA256'] ?? '')));
        $auth = (string) $request->headers->get('Authorization', '');
        $given = stripos($auth, 'Bearer ') === 0 ? trim(substr($auth, 7)) : '';

        return preg_match('/^[0-9a-f]{64}$/', $expected) === 1 && $given !== '' && hash_equals($expected, hash('sha256', $given));
    }

    /** @return list<array<string, mixed>> */
    private function toolList(): array
    {
        $list = [];
        foreach ($this->toolsets as $set) {
            foreach ($set->tools() as $tool) {
                $list[] = $tool;
            }
        }

        return $list;
    }

    /** @param array<string, mixed> $params */
    private function callTool(string|int $id, array $params, bool $modern): Response
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($args)) {
            return $this->error($id, self::E_PARAMS, 'params.name and params.arguments are required', $modern ? 400 : 200);
        }
        foreach ($this->toolsets as $set) {
            if (!in_array($name, array_column($set->tools(), 'name'), true)) {
                continue;
            }
            $failed = false;
            try {
                $text = json_encode(
                    $set->call($name, $args),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
                );
            } catch (\InvalidArgumentException | \DomainException | \OutOfBoundsException | \App\Service\Keys\MissingKeysException $e) {
                [$failed, $text] = [true, $e->getMessage()];
            } catch (\Throwable $e) {
                $this->logger->error('MCP tool failed', ['tool' => $name, 'error' => $e->getMessage()]);
                [$failed, $text] = [true, 'Internal error: ' . $e->getMessage()];
            }

            return $this->result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $failed], $modern);
        }

        return $this->error($id, self::E_PARAMS, "Unknown tool: {$name}", $modern ? 400 : 200);
    }

    private function instructions(): string
    {
        $parts = [];
        foreach ($this->toolsets as $set) {
            $parts[] = trim($set->instructions());
        }

        return implode("\n\n", array_filter($parts));
    }

    /** @return array{name: string, version: string} */
    private function serverInfo(): array
    {
        return ['name' => (string) ($_ENV['APP_NAME'] ?? $_SERVER['APP_NAME'] ?? 'oracul'), 'version' => '0.2.0'];
    }

    /** @param array<string, mixed> $result */
    private function result(string|int $id, array $result, bool $modern): JsonResponse
    {
        if ($modern) {
            $result = ['resultType' => 'complete'] + $result + ['_meta' => [self::META . 'serverInfo' => $this->serverInfo()]];
        }

        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass() : $result], 200);
    }

    private function unsupported(string|int $id, string $requested): JsonResponse
    {
        return $this->error($id, self::E_VERSION, 'Unsupported protocol version', 400, [
            'supported' => [self::MODERN, ...self::LEGACY],
            'requested' => $requested,
        ]);
    }

    /** @param array<string, mixed>|null $data */
    private function error(string|int|null $id, int $code, string $message, int $status, ?array $data = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message] + ($data !== null ? ['data' => $data] : []);

        return $this->json(['jsonrpc' => '2.0'] + ($id !== null ? ['id' => $id] : []) + ['error' => $error], $status);
    }

    /** @param array<string, mixed> $body */
    private function json(array $body, int $status): JsonResponse
    {
        $response = new JsonResponse(null, $status);
        $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $response->setData($body);

        return $response;
    }
}

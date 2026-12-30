<?php

declare(strict_types=1);

namespace App\Controller;

use App\Mcp\McpServer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Built-in MCP endpoint: POST /mcp. Outside /api/, so AuthListener does not apply; McpServer verifies MCP_KEY_SHA256.
 * All HTTP methods are routed here (with priority) so that GET returns 405 instead of the SPA index.html.
 */
final class McpController
{
    public function __construct(private readonly McpServer $server) {}

    #[Route('/mcp', name: 'mcp', priority: 100)]
    public function __invoke(Request $request): Response
    {
        return $this->server->handle($request);
    }
}

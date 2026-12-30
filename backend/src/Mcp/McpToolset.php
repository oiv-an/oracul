<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A group of MCP tools served by McpServer. Every class implementing this interface is picked up automatically.
 */
#[AutoconfigureTag(McpToolset::TAG)]
interface McpToolset
{
    public const TAG = 'mcp.toolset';

    /** What this part of the project does and how to use it; shown to the connecting model. */
    public function instructions(): string;

    /**
     * Tool definitions: name, description, inputSchema (JSON Schema object), annotations.
     *
     * @return list<array<string, mixed>>
     */
    public function tools(): array;

    /**
     * Runs one tool; the returned value is sent to the model as JSON.
     *
     * @param array<string, mixed> $args
     */
    public function call(string $name, array $args): mixed;
}

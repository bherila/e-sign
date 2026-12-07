<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use LogicException;

/**
 * One MCP tool: a declared operation of the native API, and how its result is assembled.
 *
 * Almost every tool is exactly one `GET` on `/api/v1` and returns that response unchanged. The
 * two that are not say so here, in data rather than in a handler of their own, so that what a
 * tool calls is readable in one place ({@see McpToolCatalog}) and in the generated catalog in
 * docs/api/mcp-v1.md:
 *
 *  - `$embeds` adds the `data` of further `GET`s on the same resource as properties of the
 *    result (`get_envelope` carries its field values);
 *  - `$constants` adds fixed properties the REST resource does not have (`whoami` says agents
 *    may not send, which stays false until write tools exist).
 *
 * Nothing here can reach anything but `/api/v1`, and only with `GET`.
 */
final readonly class McpTool
{
    /**
     * @param  list<array{property: string, operation: string, path: string, description: string}>  $embeds
     * @param  array<string, array{value: scalar|null, schema: array<string, mixed>}>  $constants
     */
    public function __construct(
        public Operation $operation,
        public array $embeds = [],
        public array $constants = [],
    ) {
        if (! $operation->rest instanceof RestBinding || $operation->rest->method !== 'GET') {
            throw new LogicException("MCP tool [{$operation->id}] must be bound to a GET on the native API.");
        }

        if ($operation->mcpName() === null) {
            throw new LogicException("Operation [{$operation->id}] has no MCP binding.");
        }
    }

    public function name(): string
    {
        return (string) $this->operation->mcpName();
    }

    public function rest(): RestBinding
    {
        /** @var RestBinding */
        return $this->operation->rest;
    }
}

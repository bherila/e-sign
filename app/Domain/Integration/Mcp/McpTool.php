<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Bherila\McpLaravelBridge\Capabilities\IdempotencyKey;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use LogicException;

/**
 * One MCP tool: a declared operation of the native API, and how its result is assembled.
 *
 * Every tool is exactly one call on `/api/v1` and returns that response unchanged. What a tool
 * adds is said here, in data rather than in a handler of its own, so that what a tool calls is
 * readable in one place ({@see McpToolCatalog}) and in the generated catalog in
 * docs/api/mcp-v1.md:
 *
 *  - `$embeds` (reads only) adds the `data` of further `GET`s on the same resource as
 *    properties of the result (`get_envelope` carries its field values);
 *  - `$facts` adds properties the REST resource does not have, worked out for this connection
 *    when it is made ({@see RestToolCaller}): `whoami` says whether this connection may send.
 *
 * A read's arguments other than its path ids are the query string; a write's are its JSON body,
 * except `idempotency_key`, which is the `Idempotency-Key` header the REST route honours.
 * Nothing here can reach anything but `/api/v1`.
 */
final readonly class McpTool
{
    /** The argument every write takes for its retry key, sent as the REST `Idempotency-Key` header. */
    public const IDEMPOTENCY_ARGUMENT = 'idempotency_key';

    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';

    private const METHODS = ['GET', 'POST', 'PATCH'];

    /**
     * @param  list<array{property: string, operation: string, path: string, description: string}>  $embeds
     * @param  array<string, string>  $facts  Property to what it says, each one known to {@see RestToolCaller}.
     */
    public function __construct(
        public Operation $operation,
        public array $embeds = [],
        public array $facts = [],
    ) {
        if (! $operation->rest instanceof RestBinding || ! in_array($operation->rest->method, self::METHODS, true)) {
            throw new LogicException("MCP tool [{$operation->id}] must be bound to a GET, POST or PATCH on the native API.");
        }

        if ($operation->mcpName() === null) {
            throw new LogicException("Operation [{$operation->id}] has no MCP binding.");
        }

        if ($operation->rest->method === 'GET' && ! $operation->effect->readOnly()) {
            throw new LogicException("MCP tool [{$operation->id}] changes something, so it cannot be a GET.");
        }

        if ($operation->rest->method !== 'GET' && $operation->effect->readOnly()) {
            throw new LogicException("MCP tool [{$operation->id}] only reads, so it must be a GET.");
        }

        if ($embeds !== [] && $operation->rest->method !== 'GET') {
            throw new LogicException("MCP tool [{$operation->id}] writes; only a read embeds further reads.");
        }

        if (! $operation->effect->readOnly() && $operation->safety->idempotencyKey !== IdempotencyKey::HeaderAndArgument) {
            throw new LogicException("MCP write tool [{$operation->id}] must take an idempotency key as an argument and send it as the header.");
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

    public function writes(): bool
    {
        return ! $this->operation->effect->readOnly();
    }

    /**
     * Whether a connection that may not send can still call this send tool, which then asks a
     * person to approve the send instead (issue #252).
     */
    public function asks(): bool
    {
        return in_array(McpToolCatalog::REQUEST_TAG, $this->operation->tags, true);
    }

    /** Whether the connection's permission to send decides if this tool is offered ({@see AgentSendPolicy}). */
    public function sends(): bool
    {
        return in_array(McpToolCatalog::SEND_TAG, $this->operation->tags, true);
    }
}

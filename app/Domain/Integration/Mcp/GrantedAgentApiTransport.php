<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\OAuth\AgentGrant;
use Bherila\McpLaravelBridge\Http\AgentApiMultipart;
use Bherila\McpLaravelBridge\Http\AgentApiTransport;
use Bherila\McpLaravelBridge\Http\AgentApiTransportResponse;

/**
 * Runs a tool's REST operation in-process under the OAuth grant the MCP endpoint already
 * verified ({@see ToolCallGrant} explains why the token alone would not do).
 */
final readonly class GrantedAgentApiTransport implements AgentApiTransport
{
    public function __construct(
        private AgentApiTransport $inner,
        private ToolCallGrant $toolCall,
        private AgentGrant $grant,
        private string $token,
    ) {}

    public function send(
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        ?AgentApiMultipart $multipart = null,
        array $headers = [],
    ): AgentApiTransportResponse {
        return $this->toolCall->within(
            $this->grant,
            $this->token,
            fn (): AgentApiTransportResponse => $this->inner->send($method, $path, $query, $json, $multipart, $headers),
        );
    }
}

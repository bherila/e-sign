<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Identity\Credentials\IssuedServiceCredential;
use Illuminate\Testing\TestResponse;
use stdClass;

/**
 * Raw JSON-RPC against `/api/v1/mcp`, the way an MCP client speaks Streamable HTTP: a POST
 * per message, `Accept` naming both JSON and an event stream, and the negotiated protocol
 * version on every request after `initialize`.
 *
 * The server keeps no session, so no `Mcp-Session-Id` is carried between requests.
 */
trait InteractsWithMcp
{
    protected const MCP_PATH = '/api/v1/mcp';

    protected const MCP_PROTOCOL = '2025-06-18';

    /**
     * @param  array<string, mixed>|stdClass  $params
     * @param  array<string, string>  $headers
     */
    protected function mcp(IssuedServiceCredential|string|null $credential, string $method, array|stdClass $params = new stdClass, array $headers = [], int|string $id = 1): TestResponse
    {
        $authorization = match (true) {
            $credential instanceof IssuedServiceCredential => ['Authorization' => 'Bearer '.$credential->secret],
            is_string($credential) => ['Authorization' => $credential],
            default => [],
        };

        return $this->postJson(self::MCP_PATH, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ], $authorization + $headers + [
            'Accept' => 'application/json, text/event-stream',
            'Mcp-Protocol-Version' => self::MCP_PROTOCOL,
        ]);
    }

    protected function mcpInitialize(IssuedServiceCredential|string $credential): TestResponse
    {
        return $this->mcp($credential, 'initialize', [
            'protocolVersion' => self::MCP_PROTOCOL,
            'capabilities' => new stdClass,
            'clientInfo' => ['name' => 'esign-tests', 'version' => '1.0.0'],
        ]);
    }

    /**
     * The names `tools/list` returns, in order.
     *
     * @return list<string>
     */
    protected function mcpToolNames(IssuedServiceCredential|string $credential): array
    {
        $response = $this->mcp($credential, 'tools/list')->assertOk();

        return array_column((array) $response->json('result.tools'), 'name');
    }

    /**
     * The `result` of a `tools/call`: `content`, `isError`, and `structuredContent` on success.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function mcpCall(IssuedServiceCredential|string $credential, string $tool, array $arguments = []): array
    {
        $response = $this->mcp($credential, 'tools/call', [
            'name' => $tool,
            'arguments' => $arguments === [] ? new stdClass : $arguments,
        ])->assertOk();

        $this->assertNull($response->json('error'), 'A JSON-RPC error where a tool result was expected: '.$response->getContent());

        return (array) $response->json('result');
    }

    /**
     * The REST error a failed tool call carries as its text.
     *
     * @param  array<string, mixed>  $result
     * @return array{code: string, message: string, details?: mixed}
     */
    protected function mcpToolError(array $result): array
    {
        $this->assertTrue($result['isError'] ?? false, 'Expected a tool error: '.json_encode($result));
        $body = json_decode((string) ($result['content'][0]['text'] ?? ''), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body['error'] ?? null);

        return $body['error'];
    }
}

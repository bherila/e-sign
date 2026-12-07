<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Bherila\McpLaravelBridge\Http\AgentApiTransport;
use Bherila\McpLaravelBridge\Http\AgentApiTransportResponse;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use stdClass;

/**
 * Runs a tool: the `GET` on `/api/v1` it is bound to, in-process, with the caller's own
 * credential and nothing else (the bridge's transport forwards `Authorization` and drops every
 * other header and the session). The REST route then does all of it, exactly as for a direct
 * call: authentication, the scope check, tenancy, validation, the response shape.
 *
 * A success is returned as the tool's structured result, with the same JSON as text for a
 * client that reads only text. A failure is a tool error (`isError: true`) carrying the REST
 * error body unchanged, `{"error": {"code", "message", "details"}}`, so an agent switches on
 * the same `code` an integration would: `not_found`, `insufficient_scope`, `not_completed`,
 * `validation_failed`, `invalid_cursor`.
 */
final readonly class RestToolCaller
{
    public function __construct(private AgentApiTransport $transport) {}

    /**
     * @param  array<string, mixed>  $arguments  Already validated against the tool's input schema.
     */
    public function call(McpTool $tool, array $arguments): CallToolResult
    {
        $rest = $tool->rest();
        $path = $rest->path;
        $query = [];

        foreach ($arguments as $name => $value) {
            if (in_array($name, $rest->pathParameters, true)) {
                // The schema already holds it to a ULID; encoding it anyway means nothing but one
                // path segment could ever be addressed, whatever a schema change lets through.
                $path = str_replace('{'.$name.'}', rawurlencode(self::scalar($value)), $path);

                continue;
            }

            if ($value === null) {
                continue;
            }

            // The REST API takes several values of one filter comma-separated.
            $query[$name] = is_array($value)
                ? implode(',', array_map(self::scalar(...), $value))
                : self::scalar($value);
        }

        $response = $this->transport->send('GET', $path, $query);

        if (! self::succeeded($response)) {
            return self::failure($response);
        }

        /** @var array<string, mixed> $result */
        $result = $response->json;

        foreach ($tool->embeds as $embed) {
            $embedded = $this->transport->send('GET', self::path($embed['path'], $rest->pathParameters, $arguments));

            if (! self::succeeded($embedded)) {
                return self::failure($embedded);
            }

            $result[$embed['property']] = $embedded->json['data'] ?? [];
        }

        foreach ($tool->constants as $property => $constant) {
            $result[$property] = $constant['value'];
        }

        return new CallToolResult(
            [new TextContent(self::encode($result))],
            structuredContent: $result,
        );
    }

    /**
     * @param  list<string>  $parameters
     * @param  array<string, mixed>  $arguments
     */
    private static function path(string $template, array $parameters, array $arguments): string
    {
        foreach ($parameters as $name) {
            $template = str_replace('{'.$name.'}', rawurlencode(self::scalar($arguments[$name] ?? '')), $template);
        }

        return $template;
    }

    private static function succeeded(AgentApiTransportResponse $response): bool
    {
        return $response->status >= 200 && $response->status < 300 && is_array($response->json);
    }

    private static function failure(AgentApiTransportResponse $response): CallToolResult
    {
        $body = is_array($response->json) && is_array($response->json['error'] ?? null)
            ? $response->json
            : ['error' => [
                'code' => 'internal_error',
                'message' => 'The API answered '.$response->status.' without an error body.',
            ]];

        return CallToolResult::error([new TextContent(self::encode($body))]);
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>|stdClass  $value
     */
    private static function encode(array|stdClass $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

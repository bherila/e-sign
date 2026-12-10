<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Audit\AuditChannel;
use Bherila\McpLaravelBridge\Http\AgentApiTransport;
use Bherila\McpLaravelBridge\Http\AgentApiTransportResponse;
use Closure;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use RuntimeException;
use stdClass;

/**
 * Runs a tool: the call on `/api/v1` it is bound to, in-process, with the caller's own
 * credential and nothing else (the bridge's transport forwards `Authorization` and
 * `Idempotency-Key`, and drops every other header and the session). The REST route then does
 * all of it, exactly as for a direct call: authentication, the scope check, tenancy,
 * validation, replay protection, the response shape.
 *
 * A read's arguments are its query string. A write's are its JSON body, encoded with object keys
 * sorted at every depth, so the same input is the same request body whatever order a client
 * sent it in, and a retry with the same `idempotency_key` replays the first result rather than
 * being taken for a different request. Everything a write records in the audit trail while it
 * runs carries `via: mcp` ({@see AuditChannel}).
 *
 * A success is returned as the tool's structured result, with the same JSON as text for a
 * client that reads only text. A failure is a tool error (`isError: true`) carrying the REST
 * error body unchanged, `{"error": {"code", "message", "details"}}`, so an agent switches on
 * the same `code` an integration would: `not_found`, `insufficient_scope`, `not_completed`,
 * `validation_failed`, `invalid_cursor`.
 */
final readonly class RestToolCaller
{
    /** Every fact a tool may add to its result ({@see McpTool::$facts}). */
    public const FACTS = ['agents_may_send', 'agents_may_request_send', 'limits'];

    /**
     * @param  array<string, mixed>  $facts  This connection's value of each of {@see FACTS}; a
     *                                       Closure is called when the tool runs, for a value that
     *                                       changes within the request (what is left of a limit).
     */
    public function __construct(
        private AgentApiTransport $transport,
        private AuditChannel $channel,
        private array $facts = [],
    ) {}

    /**
     * @param  array<string, mixed>  $arguments  Already validated against the tool's input schema.
     */
    public function call(McpTool $tool, array $arguments): CallToolResult
    {
        $rest = $tool->rest();
        $path = $rest->path;
        $query = [];
        $body = [];
        $headers = [];

        foreach ($arguments as $name => $value) {
            if (in_array($name, $rest->pathParameters, true)) {
                // The schema already holds it to a ULID; encoding it anyway means nothing but one
                // path segment could ever be addressed, whatever a schema change lets through.
                $path = str_replace('{'.$name.'}', rawurlencode(self::scalar($value)), $path);

                continue;
            }

            if ($tool->writes() && $name === McpTool::IDEMPOTENCY_ARGUMENT) {
                $headers[McpTool::IDEMPOTENCY_HEADER] = self::scalar($value);

                continue;
            }

            if ($tool->writes()) {
                $body[$name] = $value;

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

        $response = $tool->writes()
            ? $this->channel->within(AuditChannel::MCP, fn () => $this->transport->send(
                $rest->method,
                $path,
                json: $body === [] ? null : self::sorted($body),
                headers: $headers,
            ))
            : $this->transport->send('GET', $path, $query);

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

        foreach (array_keys($tool->facts) as $property) {
            if (! array_key_exists($property, $this->facts)) {
                throw new RuntimeException("The MCP connection was built without the fact [{$property}] the {$tool->name()} tool reports.");
            }

            $fact = $this->facts[$property];
            $result[$property] = $fact instanceof Closure ? $fact() : $fact;
        }

        return new CallToolResult(
            [new TextContent(self::encode($result))],
            structuredContent: $result,
        );
    }

    /**
     * Object keys sorted at every depth; a list keeps its order, which is its meaning.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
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

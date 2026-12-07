<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Integration\Observability\IdempotencyOutcome;
use App\Domain\Integration\Observability\RequestCorrelation;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One structured log line per `tools/call` (docs/api/mcp-v1.md, "Observability"): which tool,
 * how long it took, how it ended, who called and in which workspace, which request it was, and
 * what the idempotency layer did with a write.
 *
 *     MCP tool call {"tool":"send_envelope","outcome":"tool_error","error_code":"agent_send_disabled",
 *                    "duration_ms":4.2,"request_id":"01J…","idempotency":null,"caller_kind":"oauth",
 *                    "workspace_id":7,"oauth_client_id":"…","person_ref":"prs_…",
 *                    "connection_id":"01J…","token_ref":"tok_…"}
 *
 * `outcome` is `ok`, `tool_error` (the tool ran, or was refused, and answered `isError` with a
 * REST error whose `code` is `error_code`), or `protocol_error` (a JSON-RPC error, such as
 * arguments that do not match the schema; `error_code` is its number), and `exception` when
 * something threw. Outermost, so a refusal for scope, for the workspace's send setting and for a
 * limit are all counted and timed.
 *
 * `request_id` is the HTTP request's ({@see RequestCorrelation}), also on the `API agent request`
 * line of the in-process REST call the tool made and in the response's `X-Request-Id`.
 * `idempotency` is what the REST request's idempotency layer reported ({@see IdempotencyOutcome}):
 * null for a read, and for a write refused before it ran.
 *
 * Identifiers only, by construction: the line is built from the tool's catalog name, the error
 * code, the timing, the request id, the idempotency outcome and {@see McpCaller::logContext()}.
 * Arguments (the idempotency key among them), results, error messages, tokens, names and email
 * addresses are never read into it. A tool name that is not in the catalog is
 * logged as `(unknown)`, since a client can put anything there.
 *
 * There is no metrics facility in this application; this log line is the metric. Every field is
 * a flat scalar, so a log pipeline can count and aggregate on it as it is.
 *
 * @implements RequestHandlerInterface<CallToolResult>
 */
final readonly class ObservedToolHandler implements RequestHandlerInterface
{
    public const MESSAGE = 'MCP tool call';

    /**
     * @param  RequestHandlerInterface<CallToolResult>  $inner
     */
    public function __construct(
        private RequestHandlerInterface $inner,
        private McpToolCatalog $catalog,
        private McpCaller $caller,
        private LoggerInterface $log,
        private RequestCorrelation $correlation,
    ) {}

    public function supports(Request $request): bool
    {
        return $this->inner->supports($request);
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        if (! $request instanceof CallToolRequest) {
            return $this->inner->handle($request, $session);
        }

        $started = hrtime(true);
        // What this call's REST request reports, and nothing left over from an earlier call.
        $this->correlation->forgetIdempotency();

        try {
            $response = $this->inner->handle($request, $session);
        } catch (Throwable $exception) {
            $this->record($request, $started, 'exception', $exception::class);

            throw $exception;
        }

        [$outcome, $code] = self::outcome($response);
        $this->record($request, $started, $outcome, $code);

        return $response;
    }

    private function record(CallToolRequest $request, int $started, string $outcome, string|int|null $code): void
    {
        $tool = $this->catalog->find($request->name);

        $this->log->info(self::MESSAGE, [
            'tool' => $tool?->name() ?? '(unknown)',
            'outcome' => $outcome,
            'error_code' => $code,
            'duration_ms' => round((hrtime(true) - $started) / 1_000_000, 1),
            'request_id' => $this->correlation->requestId(),
            'idempotency' => $this->correlation->idempotency()?->value,
            ...$this->caller->logContext(),
        ]);
    }

    /**
     * @return array{0: string, 1: string|int|null}
     */
    private static function outcome(Response|Error $response): array
    {
        if ($response instanceof Error) {
            return ['protocol_error', $response->code];
        }

        $result = $response->result;

        if (! $result instanceof CallToolResult || ! $result->isError) {
            return ['ok', null];
        }

        return ['tool_error', self::errorCode($result)];
    }

    /** The REST error's `code`, and nothing else of the text, which may quote the caller's input. */
    private static function errorCode(CallToolResult $result): string
    {
        $first = $result->content[0] ?? null;

        if (! $first instanceof TextContent) {
            return 'unknown';
        }

        $decoded = is_string($first->text) ? json_decode($first->text, true) : null;
        $code = is_array($decoded) && is_array($decoded['error'] ?? null) ? ($decoded['error']['code'] ?? null) : null;

        return is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 ? $code : 'unknown';
    }
}

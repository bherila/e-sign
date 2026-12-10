<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Illuminate\Cache\RateLimiter;

/**
 * How many tool calls an MCP caller may make (docs/api/mcp-v1.md, "Limits").
 *
 * Two allowances, both counted per caller ({@see McpCaller}: a service credential's own, or a
 * person's across every OAuth client they have connected), so a credential and a person never
 * spend each other's:
 *
 * - **tool calls**: every `tools/call`, `esign.mcp.limits.tool_calls_per_minute` a minute;
 * - **send tool calls**: the tools that email people (send_envelope, cancel_envelope,
 *   resend_invitation; {@see McpToolCatalog::SEND_TAG}), `esign.mcp.limits.send_calls_per_hour`
 *   an hour, on top of the first. Stricter because a loop of those reaches inboxes, not tables.
 *
 * A call over either is refused before it runs, as a tool error carrying the REST API's own 429
 * body: `too_many_requests` with `details.retry_after_seconds` (as `resend_invitation`'s cooldown
 * already answers), and the MCP response carries `Retry-After` too (App\Http\Controllers\Api\V1\
 * McpController). A refused call is not counted, so waiting is always enough. `initialize` and
 * `tools/list` are not counted: they run nothing.
 *
 * Only the MCP endpoint is limited. The REST API keeps its documented stance of no overall
 * request limit (docs/api/native-v1.md); its only ceiling is on failed authentications.
 *
 * Scoped to the request, because it also remembers the last refusal for the response header.
 */
final class ToolCallLimits
{
    public const TOOL_CALLS = 'tool_calls';

    public const SEND_TOOL_CALLS = 'send_tool_calls';

    private const KEY_PREFIX = 'esign:mcp:limit:';

    private ?int $retryAfter = null;

    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * Count one call, or refuse it.
     *
     * @return array{code: string, message: string, details: array<string, int|string>}|null The REST error to answer with, or null to run the call.
     */
    public function attempt(McpCaller $caller, bool $sends): ?array
    {
        $buckets = $sends ? [self::TOOL_CALLS, self::SEND_TOOL_CALLS] : [self::TOOL_CALLS];
        $taken = [];

        foreach ($buckets as $bucket) {
            ['limit' => $limit, 'window_seconds' => $window] = self::ceiling($bucket);

            if ($limit === null) {
                continue;
            }

            $key = $this->key($caller, $bucket);

            if ($this->limiter->increment($key, $window) <= $limit) {
                $taken[] = [$key, $window];

                continue;
            }

            // Not counted: neither this allowance nor any taken before it for the same call.
            $this->limiter->decrement($key, $window);

            foreach ($taken as [$takenKey, $takenWindow]) {
                $this->limiter->decrement($takenKey, $takenWindow);
            }

            $retryAfter = max(1, $this->limiter->availableIn($key));
            $this->retryAfter = max($this->retryAfter ?? 0, $retryAfter);

            return [
                'code' => 'too_many_requests',
                'message' => self::message($caller, $bucket, $limit, $window, $retryAfter),
                'details' => [
                    'reason' => $bucket === self::SEND_TOOL_CALLS ? 'send_tool_call_limit' : 'tool_call_limit',
                    'limit' => $limit,
                    'window_seconds' => $window,
                    'retry_after_seconds' => $retryAfter,
                ],
            ];
        }

        return null;
    }

    /**
     * What `whoami` reports as `limits`: each allowance, and how much of it is left now.
     *
     * @return array{applies_to: string, tool_calls: array{limit: int|null, window_seconds: int, remaining: int|null}, send_tool_calls: array{limit: int|null, window_seconds: int, remaining: int|null, tools: list<string>}}
     */
    public function report(McpCaller $caller, McpToolCatalog $catalog): array
    {
        $sendTools = array_values(array_map(
            static fn (McpTool $tool): string => $tool->name(),
            array_filter($catalog->tools(), static fn (McpTool $tool): bool => $tool->sends()),
        ));

        return [
            'applies_to' => $caller->appliesTo(),
            self::TOOL_CALLS => $this->bucketReport($caller, self::TOOL_CALLS),
            self::SEND_TOOL_CALLS => [...$this->bucketReport($caller, self::SEND_TOOL_CALLS), 'tools' => $sendTools],
        ];
    }

    /** Forget any refusal of an earlier request, before this one's are counted. */
    public function beginRequest(): void
    {
        $this->retryAfter = null;
    }

    /** The longest wait a refusal in this request asked for, for the response's `Retry-After`. */
    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /**
     * @return array{limit: int|null, window_seconds: int, remaining: int|null}
     */
    private function bucketReport(McpCaller $caller, string $bucket): array
    {
        ['limit' => $limit, 'window_seconds' => $window] = self::ceiling($bucket);

        return [
            'limit' => $limit,
            'window_seconds' => $window,
            'remaining' => $limit === null ? null : max(0, $this->limiter->remaining($this->key($caller, $bucket), $limit)),
        ];
    }

    /**
     * The configured ceiling; null when an operator has set it to 0 (no limit).
     *
     * @return array{limit: int|null, window_seconds: int}
     */
    public static function ceiling(string $bucket): array
    {
        [$setting, $window] = $bucket === self::SEND_TOOL_CALLS
            ? ['esign.mcp.limits.send_calls_per_hour', 3600]
            : ['esign.mcp.limits.tool_calls_per_minute', 60];
        $limit = max(0, (int) config($setting, 0));

        return ['limit' => $limit === 0 ? null : $limit, 'window_seconds' => $window];
    }

    /** Hashed, like the authentication throttle's: a cache store is shared infrastructure. */
    private function key(McpCaller $caller, string $bucket): string
    {
        return self::KEY_PREFIX.$bucket.':'.hash('sha256', $caller->allowance);
    }

    private static function message(McpCaller $caller, string $bucket, int $limit, int $window, int $retryAfter): string
    {
        $whose = $caller->appliesTo() === 'person' ? 'Your agents have' : 'This credential has';
        $what = $bucket === self::SEND_TOOL_CALLS
            ? "made {$limit} calls of the tools that email people (send, cancel, resend) in the last hour"
            : "made {$limit} tool calls in the last minute";

        return "{$whose} {$what}, the most allowed. Try again in {$retryAfter} seconds.";
    }
}

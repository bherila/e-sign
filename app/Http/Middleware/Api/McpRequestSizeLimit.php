<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP endpoint's request-body ceiling, `esign.mcp.max_request_bytes`, enforced before
 * anything decodes the body (docs/api/mcp-v1.md).
 *
 * The bridge's edge middleware checks the same ceiling, but as route middleware it runs after
 * Laravel's global `TrimStrings` and `ConvertEmptyStringsToNull`, which decode and walk a JSON
 * body first: an unauthenticated caller could make a worker allocate and traverse any body the
 * SAPI accepts before the refusal. So this runs in the global stack, ahead of the framework's
 * defaults (bootstrap/app.php), scoped here to the MCP path, as FirmaRequestSizeLimit is for
 * the compatibility facade. Every other route passes straight through, and so does the MCP path
 * while the endpoint is switched off, which then answers like any address that does not exist.
 *
 * The size is the declared `Content-Length` when the client sent one, and the received body
 * measured directly when it did not, as with a chunked request. The refusal is the bridge's own
 * (`413`, `{"message"}`), private and `no-store` like every other answer from this endpoint.
 */
class McpRequestSizeLimit
{
    public const PATH = 'api/v1/mcp';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is(self::PATH) || ! (bool) config('esign.mcp.enabled', false)) {
            return $next($request);
        }

        $limit = (int) config('esign.mcp.max_request_bytes', 262_144);
        $declared = $request->headers->get('Content-Length');
        $size = $declared !== null && ctype_digit($declared) ? (int) $declared : strlen($request->getContent());

        if ($size > $limit) {
            $refusal = new JsonResponse(['message' => 'MCP request exceeds the configured limit.'], 413);
            $refusal->headers->set('Cache-Control', 'no-store, private');
            $refusal->headers->set('X-Content-Type-Options', 'nosniff');

            return $refusal;
        }

        return $next($request);
    }
}

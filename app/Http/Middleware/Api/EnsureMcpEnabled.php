<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ErrorCode;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP endpoint's kill switch, `esign.mcp.enabled`.
 *
 * Outermost on every MCP route, so a switched-off endpoint answers exactly what an address that
 * never existed answers on this API, before a credential is looked at or a preflight is honoured.
 * Read per request rather than when routes are registered, so a cached route table and a
 * long-lived worker both follow the setting.
 */
class EnsureMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('esign.mcp.enabled', false)) {
            return self::notFound();
        }

        return $next($request);
    }

    /**
     * What an address that does not exist answers on this API. Also the answer of a workspace
     * that has switched MCP access off ({@see EnsureWorkspaceMcpEnabled}).
     */
    public static function notFound(): JsonResponse
    {
        $refusal = ApiException::of(
            ErrorCode::NotFound,
            'No such endpoint on the native API. GET /api/v1/openapi.json lists everything that exists.',
        );

        return response()->json($refusal->toArray(), $refusal->status());
    }
}

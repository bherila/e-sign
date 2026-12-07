<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Integration\Mcp\McpServerFactory;
use App\Domain\Integration\Mcp\McpSessionPrincipal;
use App\Domain\Integration\Mcp\ToolCallLimits;
use App\Http\Controllers\Controller;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use Bherila\McpLaravelBridge\Http\SdkMiddlewareProfile;
use Bherila\McpLaravelBridge\Http\StreamableHttpResponder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/api/v1/mcp`: the MCP endpoint, Streamable HTTP (docs/api/mcp-v1.md).
 *
 * By the time a POST gets here the route has checked the kill switch, the bridge's HTTP edge
 * (exact Host, allow-listed browser Origin, bounded body, no JSON-RPC batch, private no-store
 * responses), the caller's credential or OAuth token, the workspace's own "MCP access" switch, and
 * `mcp:use`. What is left is the MCP server for this
 * credential and the SDK's transport. An OPTIONS preflight is answered by the edge and only
 * reaches here to be given an empty body.
 */
class McpController extends Controller
{
    public function __invoke(
        Request $request,
        McpServerFactory $servers,
        StreamableHttpResponder $responder,
        McpHttpPolicy $policy,
        ToolCallLimits $limits,
        CurrentPrincipal $principal,
    ): Response {
        if ($request->isMethod('OPTIONS')) {
            return response()->noContent();
        }

        // Scoped to the request, but a long-lived worker may hand the same instance on.
        $limits->beginRequest();

        $response = $responder->run(
            request: $request,
            server: $servers->make($request),
            middleware: SdkMiddlewareProfile::forHardenedLaravelEdge(),
            maxBodyBytes: $policy->maxRequestBodyBytes,
            principal: McpSessionPrincipal::of($principal),
        );

        // A tool call refused for a limit is a tool error inside a 200, as the specification has
        // it; the header says the same wait for a client that reads HTTP rather than the result.
        $retryAfter = $limits->retryAfter();

        if ($retryAfter !== null) {
            $response->headers->set('Retry-After', (string) $retryAfter);
        }

        return $response;
    }
}

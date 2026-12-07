<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integration\Mcp\McpServerFactory;
use App\Http\Controllers\Controller;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use Bherila\McpLaravelBridge\Http\SdkMiddlewareProfile;
use Bherila\McpLaravelBridge\Http\StreamableHttpResponder;
use Bherila\McpLaravelBridge\Mcp\CredentialSessionNamespace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/api/v1/mcp`: the MCP endpoint, Streamable HTTP (docs/api/mcp-v1.md).
 *
 * By the time a POST gets here the route has checked the kill switch, the bridge's HTTP edge
 * (exact Host, allow-listed browser Origin, bounded body, no JSON-RPC batch, private no-store
 * responses), the service credential, and `mcp:use`. What is left is the MCP server for this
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
    ): Response {
        if ($request->isMethod('OPTIONS')) {
            return response()->noContent();
        }

        return $responder->run(
            request: $request,
            server: $servers->make($request),
            middleware: SdkMiddlewareProfile::forHardenedLaravelEdge(),
            maxBodyBytes: $policy->maxRequestBodyBytes,
            principal: CredentialSessionNamespace::principal($request),
        );
    }
}

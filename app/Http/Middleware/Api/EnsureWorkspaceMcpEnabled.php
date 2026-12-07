<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Identity\Agents\McpAccessSetting;
use App\Domain\Identity\Credentials\CurrentPrincipal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The workspace's own MCP kill switch, "MCP access" ({@see McpAccessSetting}).
 *
 * Right after authentication on the MCP endpoint, because only then is the caller's workspace
 * known. A caller whose workspace has turned MCP access off gets exactly what
 * {@see EnsureMcpEnabled} answers for an instance that has switched the endpoint off: 404, as
 * if the address did not exist, so no tool is listed and none runs. Ahead of the `mcp:use`
 * check, so the answer does not depend on what the credential holds.
 *
 * Only on the MCP route. The REST API ignores the setting, and so does the in-process REST call
 * a tool makes (it never passes through this route).
 */
class EnsureWorkspaceMcpEnabled
{
    public function __construct(
        private readonly CurrentPrincipal $principal,
        private readonly McpAccessSetting $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $workspaceId = $this->principal->workspaceId();

        if ($workspaceId === null || ! $this->access->allows($workspaceId)) {
            return EnsureMcpEnabled::notFound();
        }

        return $next($request);
    }
}

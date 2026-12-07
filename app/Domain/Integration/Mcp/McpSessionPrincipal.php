<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use LogicException;

/**
 * Who a request to the MCP endpoint authenticated as, for the SDK's session binding: a stable,
 * non-secret identifier for the credential itself, never for how the header spelled it.
 *
 * The REST API accepts a service credential both as `Authorization: Bearer <secret>` and as
 * `Authorization: <secret>` (App\Http\Middleware\AuthenticateServiceCredential), so a namespace
 * read off the bearer token would have nothing to read for the second form. This one comes from
 * what the middleware bound: the service credential's row, or the agent grant's access-token id.
 * Both forms of the same credential therefore share a namespace, and two credentials never do.
 */
final class McpSessionPrincipal
{
    public static function of(CurrentPrincipal $principal): string
    {
        $grant = $principal->agentGrant();

        if ($grant !== null) {
            return hash('sha256', 'oauth-access-token:'.$grant->tokenId);
        }

        $credential = $principal->credential();

        if ($credential !== null) {
            return hash('sha256', 'service-credential:'.$credential->getKey());
        }

        // The route authenticates before this runs; reaching here unauthenticated is a wiring
        // fault, and a shared namespace is never the answer to it.
        throw new LogicException('MCP session binding requires an authenticated credential.');
    }
}

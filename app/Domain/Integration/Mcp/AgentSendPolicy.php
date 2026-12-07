<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationPolicy;
use Bherila\McpLaravelBridge\Capabilities\Principal;

/**
 * Withholds the tools that reach a person — cancelling an envelope, resending an invitation
 * (tagged {@see McpToolCatalog::SEND_TAG}) — unless this connection may send
 * ({@see CredentialPrincipal::maySend()}): for an agent holding a person's OAuth token, that
 * person's agent permissions in the workspace (issue #249, ceiling and own choice both on); for a
 * service credential, its own "may send" flag. The REST API refuses the same operations to an
 * OAuth agent the same way (App\Http\Middleware\Api\EnsureAgentMaySend).
 *
 * Sending itself is never withheld (it also carries {@see McpToolCatalog::REQUEST_TAG}): a
 * connection that may not send asks to instead, and a person approves or declines the request in
 * the app (issue #252).
 *
 * Checked after scope, so a credential without `envelopes:write` is told about the scope, which
 * is the thing it could ask for first. A withheld tool is not listed, and a call by name is
 * refused with `agent_send_disabled` ({@see WithheldToolHandler}) before anything runs. Drafts
 * are never withheld by it: preparing one reaches nobody.
 */
final readonly class AgentSendPolicy implements OperationPolicy
{
    /** The reason code, and the `error.code` of a refused call. */
    public const DISABLED = 'agent_send_disabled';

    public function withhold(Principal $principal, Operation $operation): ?string
    {
        if (! in_array(McpToolCatalog::SEND_TAG, $operation->tags, true)) {
            return null;
        }

        // send_envelope is offered either way: a connection that may not send asks to, and a
        // person approves or declines it (issue #252). The REST route decides which happens.
        if (in_array(McpToolCatalog::REQUEST_TAG, $operation->tags, true)) {
            return null;
        }

        return $principal instanceof CredentialPrincipal && $principal->maySend() ? null : self::DISABLED;
    }
}

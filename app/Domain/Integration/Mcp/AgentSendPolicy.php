<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationPolicy;
use Bherila\McpLaravelBridge\Capabilities\Principal;

/**
 * Withholds the tools that reach a person — sending an envelope, cancelling one, resending an
 * invitation (tagged {@see McpToolCatalog::SEND_TAG}) — unless the workspace's owner or an
 * administrator turned "Agents may send envelopes" on.
 *
 * It applies to every agent alike: one connected with a service credential and one holding a
 * person's OAuth token (issue #242), whatever that person's role.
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

        return $principal instanceof CredentialPrincipal && $principal->agentsMaySend() ? null : self::DISABLED;
    }
}

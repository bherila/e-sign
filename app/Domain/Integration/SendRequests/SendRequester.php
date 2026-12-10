<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests;

use App\Domain\Identity\Audit\AuditChannel;
use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\OAuth\AgentGrant;
use App\Models\User;
use LogicException;

/**
 * Who is asking to send: a person's agent (the person, and the OAuth client acting for them), or
 * a service credential, and whether it asked over MCP or REST. Built from the verified caller
 * only ({@see fromPrincipal()}); nothing a client sends contributes to it.
 */
final readonly class SendRequester
{
    private function __construct(
        public string $via,
        public ?User $person = null,
        public ?string $clientId = null,
        public ?string $clientName = null,
        public ?ServiceCredential $credential = null,
    ) {}

    public static function agent(AgentGrant $grant, string $via): self
    {
        return new self($via, person: $grant->person, clientId: $grant->clientId, clientName: $grant->clientName);
    }

    public static function credential(ServiceCredential $credential, string $via): self
    {
        return new self($via, credential: $credential);
    }

    /**
     * Whether this API caller's send must be asked for rather than made, and if so, who is asking.
     *
     * Null means the caller sends. A person's agent asks whenever the person's agent permissions
     * do not let it send (App\Domain\Identity\Agents\MemberAgentPermissions). A service credential
     * is an integration and sends over REST as its scopes allow; over MCP it asks unless an owner
     * or administrator let it send (`mcp_may_send`). Whether the call came through MCP is the audit
     * channel the MCP endpoint sets around the REST call it makes (AuditChannel), which no client
     * can set. Who may ask at all is decided before this: holding `envelopes:write`.
     */
    public static function forSend(CurrentPrincipal $principal, AuditChannel $channel): ?self
    {
        $via = $channel->current() === AuditChannel::MCP ? SendRequest::VIA_MCP : SendRequest::VIA_REST;
        $grant = $principal->agentGrant();

        if ($grant !== null) {
            return $grant->maySend ? null : self::agent($grant, $via);
        }

        $credential = $principal->credential();

        if ($credential !== null && $via === SendRequest::VIA_MCP && ! $credential->mcp_may_send) {
            return self::credential($credential, $via);
        }

        return null;
    }

    public static function fromPrincipal(CurrentPrincipal $principal, string $via): self
    {
        $grant = $principal->agentGrant();

        if ($grant !== null) {
            return self::agent($grant, $via);
        }

        $credential = $principal->credential();

        if ($credential === null) {
            throw new LogicException('A send request is made only by an authenticated API caller.');
        }

        return self::credential($credential, $via);
    }
}

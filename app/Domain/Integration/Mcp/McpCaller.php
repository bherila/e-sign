<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\OAuth\AgentGrant;
use LogicException;

/**
 * Who is calling the MCP endpoint, as its limits and its log lines need to know it, and nothing
 * more: whose allowance a call spends ({@see ToolCallLimits}) and how a log line names the caller
 * ({@see ObservedToolHandler}).
 *
 * - A **service credential** has an allowance of its own, and is named in logs by its public
 *   prefix (`esk_…`), which docs/operations/service-credentials.md already calls safe to log.
 * - An agent holding a person's **OAuth** token spends that **person's** allowance, shared by every
 *   client they have connected, so connecting a second client buys a runaway agent nothing. It is
 *   named in logs by the OAuth client's id, an opaque reference to the person, the connection's
 *   public id and an opaque reference to the access token ({@see AgentGrant::logContext()}).
 *   Never by the person's name or email address, and never by the token.
 */
final readonly class McpCaller
{
    public const SERVICE_CREDENTIAL = 'service_credential';

    public const OAUTH = 'oauth';

    /**
     * @param  self::SERVICE_CREDENTIAL|self::OAUTH  $kind
     * @param  array{oauth_client_id: string, person_ref: string, connection_id: string|null, token_ref: string}|null  $grant
     */
    private function __construct(
        public string $kind,
        public string $allowance,
        public int $workspaceId,
        public ?string $credentialPrefix,
        private ?array $grant,
    ) {}

    public static function of(CurrentPrincipal $principal): self
    {
        $grant = $principal->agentGrant();

        if ($grant !== null) {
            return new self(
                self::OAUTH,
                'person:'.$grant->person->getKey(),
                (int) $grant->workspace->getKey(),
                null,
                $grant->logContext(),
            );
        }

        $credential = $principal->credential();

        if ($credential === null) {
            throw new LogicException('The MCP endpoint is reached only by an authenticated caller.');
        }

        return new self(
            self::SERVICE_CREDENTIAL,
            'credential:'.$credential->getKey(),
            $credential->workspace_id,
            $credential->prefix,
            null,
        );
    }

    /** What its allowance is: one credential's own, or one person's across their connections. */
    public function appliesTo(): string
    {
        return $this->kind === self::OAUTH ? 'person' : 'credential';
    }

    /**
     * How a log line names this caller. Identifiers only.
     *
     * @return array<string, string|int|null>
     */
    public function logContext(): array
    {
        return [
            'caller_kind' => $this->kind,
            'workspace_id' => $this->workspaceId,
            ...($this->credentialPrefix !== null ? ['credential_prefix' => $this->credentialPrefix] : []),
            ...($this->grant ?? []),
        ];
    }
}

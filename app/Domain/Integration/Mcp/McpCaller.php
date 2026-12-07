<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Credentials\CurrentPrincipal;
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
 *   named in logs by the OAuth client's id. Never by the person's name or email address.
 */
final readonly class McpCaller
{
    public const SERVICE_CREDENTIAL = 'service_credential';

    public const OAUTH = 'oauth';

    /**
     * @param  self::SERVICE_CREDENTIAL|self::OAUTH  $kind
     */
    private function __construct(
        public string $kind,
        public string $allowance,
        public int $workspaceId,
        public ?string $credentialPrefix,
        public ?string $oauthClientId,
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
                $grant->clientId,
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
     * @return array{caller_kind: string, workspace_id: int, credential_prefix?: string, oauth_client_id?: string}
     */
    public function logContext(): array
    {
        return [
            'caller_kind' => $this->kind,
            'workspace_id' => $this->workspaceId,
            ...($this->credentialPrefix !== null ? ['credential_prefix' => $this->credentialPrefix] : []),
            ...($this->oauthClientId !== null ? ['oauth_client_id' => $this->oauthClientId] : []),
        ];
    }
}

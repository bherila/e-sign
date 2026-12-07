<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\OAuth\AgentGrant;

/**
 * Whose `Idempotency-Key` a row is: a service credential, or an agent's OAuth grant — the
 * person, the workspace and the client together (issue #242). Keys never cross owners, so two
 * callers that happen to pick the same key cannot replay each other's responses.
 */
final readonly class IdempotencyOwner
{
    private function __construct(
        public string $column,
        public int|string $value,
    ) {}

    public static function credential(ServiceCredential $credential): self
    {
        return new self('credential_id', (int) $credential->getKey());
    }

    public static function agent(AgentGrant $grant): self
    {
        return new self('oauth_owner', $grant->idempotencyOwner());
    }

    /** @return array<string, int|string> */
    public function attributes(): array
    {
        return [$this->column => $this->value];
    }
}

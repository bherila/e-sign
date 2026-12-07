<?php

declare(strict_types=1);

namespace App\Domain\Identity\Agents;

use RuntimeException;

/**
 * An agent permission change this application will not make, and the stable reason why
 * ({@see AgentPermissions}). The message is written for the person who asked; the code is what a
 * caller branches on.
 */
final class AgentPermissionRefused extends RuntimeException
{
    public const NOT_PERMITTED = 'not_permitted';

    public const OWNER_ONLY = 'owner_only';

    public const ABOVE_CEILING = 'above_ceiling';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notPermitted(): self
    {
        return new self(
            self::NOT_PERMITTED,
            'Only an owner or an administrator of this workspace can change what its members\' agents may do.',
        );
    }

    public static function ownerOnly(): self
    {
        return new self(
            self::OWNER_ONLY,
            'Only an owner can change what an owner\'s agents may do.',
        );
    }

    public static function aboveCeiling(): self
    {
        return new self(
            self::ABOVE_CEILING,
            'An owner or administrator of this workspace has not allowed this for you, so you cannot turn it on.',
        );
    }

    /** The HTTP status a refusal answers with. */
    public function status(): int
    {
        return $this->reason === self::ABOVE_CEILING ? 422 : 403;
    }
}

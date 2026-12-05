<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use RuntimeException;

/**
 * A change to a contract's history that the current state says no to: the contract or instrument
 * is not in this workspace, a legal hold forbids moving anything, or the request asks for
 * something that is already so. Answered as `404 not_found` for `not_found` and `409 conflict`
 * otherwise, with `details.reason` naming which.
 */
final class ContractChangeRefused extends RuntimeException
{
    public const NOT_FOUND = 'not_found';

    /** A contract under legal hold keeps its instruments where they are. */
    public const LEGAL_HOLD = 'legal_hold';

    /** The instrument is already in that contract. */
    public const SAME_CONTRACT = 'same_contract';

    /** The instrument moved to another contract after the request named it; ask again there. */
    public const MOVED = 'instrument_moved';

    /** A link to a contract can be set or changed only while the envelope is a draft. */
    public const NOT_DRAFT = 'envelope_not_draft';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(public readonly string $reason, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $what, string $message): self
    {
        return new self(self::NOT_FOUND, $message, ['resource' => $what]);
    }
}

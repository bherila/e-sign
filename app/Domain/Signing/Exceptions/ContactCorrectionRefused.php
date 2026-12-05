<?php

declare(strict_types=1);

namespace App\Domain\Signing\Exceptions;

/**
 * A sender asked to correct a recipient's name or address after send, and it was not done.
 *
 * The envelope's own state is IllegalTransition's to refuse (`correct_contact` is legal from
 * `sent` and `in_progress` only). These are the recipient-level reasons, each a stable token the
 * sender's page and the native error body carry:
 *
 * - `already_acted`: they have signed or declined. What they did was done as the person at that
 *   address, and the evidence says so; rewriting the address afterwards would make it say
 *   something else.
 * - `copy_recipient`: a cc recipient. They are sent the finished agreement and nothing else, and a
 *   wrong address there is corrected by sending the copy on, not by rewriting the agreement's
 *   parties after the fact.
 * - `values_submitted`: they have already filled in fields. Those values came from whoever held
 *   the old link; handing them to the person at the new address as if they were theirs would be
 *   worse than starting again. Cancel and send a new agreement instead.
 */
final class ContactCorrectionRefused extends SigningException
{
    public const ALREADY_ACTED = 'already_acted';

    public const COPY_RECIPIENT = 'copy_recipient';

    public const VALUES_SUBMITTED = 'values_submitted';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function alreadyActed(): self
    {
        return new self('This recipient has already signed or declined, so their details can no longer be corrected.', self::ALREADY_ACTED);
    }

    public static function copyRecipient(): self
    {
        return new self('This recipient only receives a copy of the finished agreement; their details cannot be corrected after send.', self::COPY_RECIPIENT);
    }

    public static function valuesSubmitted(): self
    {
        return new self('This recipient has already filled in part of the agreement, so their address cannot be changed. Cancel it and send a new one instead.', self::VALUES_SUBMITTED);
    }

    public function code(): string
    {
        return 'contact_correction_refused';
    }
}

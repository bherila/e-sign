<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Contracts;

use App\Domain\Evidence\Retention\RecipientEraser;

/**
 * Copies of a recipient's contact details that live outside this module, and that a privacy
 * erasure must reach as well.
 *
 * {@see RecipientEraser} rewrites every row in Signing and
 * Delivery that carries an erased person's name or address. A module above Evidence can keep
 * its own copy — the Contracts module lists a contract's counterparties as plain text taken
 * from the original's signers — and Evidence must not import it, so the eraser asks through
 * this port, inside its own transaction, and records what was rewritten on the same audit
 * event.
 *
 * There is deliberately **no default binding**, for the same reason as
 * {@see RetentionAnchors}: an eraser that could not reach a copy would report an erasure that
 * left the address in cleartext, so an unbound port fails when the eraser is resolved instead.
 */
interface RecipientContactCopies
{
    /**
     * Replace the erased person's contact details wherever this module copied them from the
     * given envelope.
     *
     * Matched on the address, case-insensitively, and only within copies taken from this one
     * envelope: a different party who shares the mailbox elsewhere keeps their own records.
     *
     * Called inside the eraser's transaction, after the recipient row has been rewritten (so
     * its row lock is held). A module that copies recipients must read them with a locking
     * read in its own transaction, and find its copies here with locking reads, so that a copy
     * made concurrently with an erasure is either made from the tombstones or found and
     * rewritten here — never left with the erased details.
     *
     * @return list<string> The columns that held a copy and were rewritten, named
     *                      `table.column`, for the audit event. Empty when nothing matched.
     */
    public function erase(int $envelopeId, string $previousEmail, string $tombstoneName, string $tombstoneEmail): array;
}

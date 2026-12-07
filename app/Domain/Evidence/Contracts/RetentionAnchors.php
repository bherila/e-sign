<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Contracts;

use App\Domain\Evidence\Retention\RetentionSweeper;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Something outside this module that an executed envelope belongs to, and that decides how long
 * the envelope must be kept.
 *
 * Retention counts the executed-document window from an envelope's `completed_at`. That is
 * right for an agreement that stands alone and wrong for one that is part of an ongoing
 * contract: the document that created a relationship still in force is the last thing that
 * may be destroyed. The Contracts module owns that answer, and Evidence must not import it
 * (the dependency runs the other way: Contracts uses Evidence for retention and legal hold), so
 * the question is asked through this port.
 *
 * Two facts per envelope, both answered with database predicates so the sweep stays one query
 * and stays on the query builder (rule 3 in {@see RetentionSweeper}):
 *
 * - **Retained:** an anchor keeps the envelope past the cutoff. For a contract, that is any
 *   contract that has not ended, or ended on or after the cutoff — the window counts from the
 *   contract's end, not from the envelope's completion.
 * - **Held:** an anchor carries a legal hold that covers the envelope. A hold on a contract
 *   covers every instrument's envelope, for every deletion path, not only the sweep.
 *
 * There is deliberately **no default binding** in the Evidence module. A deployment that could
 * not ask whether a contract still needs an agreement must not be able to sweep executed
 * agreements at all, so an unbound port fails when the sweeper is resolved rather than
 * answering "nothing is anchored". `App\Providers\ContractsServiceProvider` binds it.
 *
 * Every method takes an `envelopes` query or id and reads through the query builder, so a
 * soft-deleted envelope is answered for exactly like a live one.
 */
interface RetentionAnchors
{
    /**
     * Narrow a query over `envelopes` to the rows no anchor retains past `$cutoff` and none
     * holds. Envelopes that belong to no anchor at all pass through unchanged.
     */
    public function whereReleased(Builder $envelopes, CarbonImmutable $cutoff): Builder;

    /** Narrow a query over `envelopes` to the rows an anchor-level legal hold covers. */
    public function whereHeld(Builder $envelopes): Builder;

    /**
     * Why an anchor keeps this envelope past `$cutoff` right now, or null when none does. The
     * apply-time re-check: a plan is printed to a human before it runs.
     */
    public function retentionReason(int $envelopeId, CarbonImmutable $cutoff): ?string;

    /** The anchor-level legal hold covering this envelope, described for an operator, or null. */
    public function holdReason(int $envelopeId): ?string;

    /**
     * Take the row locks of every anchor that can keep or hold this envelope, in id order.
     *
     * Called inside a transaction that already holds the envelope's own row lock: envelope
     * first, anchors second, is the order every path that decides to destroy or preserve takes
     * them in (docs/operations/retention.md, "How retention and preservation are serialized").
     * An anchor's own writers — a hold placed on a contract, a correction that moves its end —
     * lock the anchor row, so once this returns none of them is part-way through, and the
     * answers {@see retentionReason()} and {@see holdReason()} give are the committed ones.
     * Locks compile to nothing on SQLite; the caller's conditional write through
     * {@see whereReleased()} is what holds there.
     */
    public function lockFor(int $envelopeId): void;
}

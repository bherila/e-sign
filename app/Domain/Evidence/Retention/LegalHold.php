<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention;

use App\Domain\Evidence\Contracts\RetentionAnchors;
use App\Domain\Evidence\Retention\Exceptions\LegalHoldActive;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Places and releases the application's own deletion restriction on one envelope.
 *
 * ## What a hold here is, and what it is not
 *
 * It is a column that every deletion path in this module consults, plus a pair of audit
 * events. It is **not** bucket-enforced legal hold and **not** WORM: Garage's documented S3
 * implementation offers neither Object Lock nor object versioning, and AGENTS.md forbids
 * describing the storage as though it did. Anyone with database access and a willingness to
 * write SQL can clear the column. What the hold actually buys is that no *routine* path —
 * no scheduled sweep, no privacy erasure, no blob purge — will remove a held agreement, and
 * that both the placement and the release are on the record. Resistance to a determined
 * deletion comes from independently administered off-host copies, which is why
 * docs/operations/backups.md exists.
 *
 * ## Why placing twice is refused
 *
 * A second placement would rewrite `legal_hold_at`, and that timestamp is frequently the
 * fact somebody later needs: when the instruction to preserve arrived. Re-placing is
 * therefore an error naming the existing hold rather than a silent no-op or an overwrite.
 * Releasing a hold that is not there is refused for the mirror-image reason — an operator
 * who thinks they just released a hold, and did not, will act on that belief.
 *
 * ## Why a reason is mandatory both ways
 *
 * The release is the interesting half. A hold with no recorded reason for its release is a
 * hold that looks like it expired on its own, and the next reader cannot tell an authorized
 * release from a mistake. Both commands require `--reason`.
 *
 * ## Holds placed on something the envelope belongs to
 *
 * A hold can also be placed on a contract, and it covers every instrument's envelope
 * ({@see RetentionAnchors}). {@see isHeld()} — which every deletion path asks — answers yes for
 * either kind. {@see place()} and {@see release()} manage only the envelope's own columns: a
 * contract's hold is placed and released on the contract, and releasing an envelope's own hold
 * never releases the contract's.
 *
 * ## Racing the purge
 *
 * Placing and releasing take the envelope's row lock, the same lock {@see BlobPurger} holds while
 * it decides, and write through a conditional update that refuses if the purge has already
 * recorded its decision. So a hold either lands first, and the purge sees it and keeps the
 * bytes, or arrives after `purge_decided_at` is set and is refused with the time destruction
 * began. It never reports a preservation it cannot deliver (docs/operations/retention.md, "How
 * retention and preservation are serialized").
 */
final readonly class LegalHold
{
    public const PLACED = 'retention.legal_hold.placed';

    public const RELEASED = 'retention.legal_hold.released';

    /** Matches `envelopes.legal_hold_reason`; the column, not the sentence, is the limit. */
    public const MAX_REASON_LENGTH = 500;

    public function __construct(
        private AuditRecorder $audit,
        private RetentionAnchors $anchors,
        private ConnectionInterface $db,
    ) {}

    /** True while any hold — the envelope's own, or one on a contract it belongs to — covers it. */
    public function isHeld(Envelope $envelope): bool
    {
        return $this->hasOwnHold($envelope) || $this->anchorHold((int) $envelope->getKey()) !== null;
    }

    /** The hold on something this envelope belongs to (a contract), described, or null. */
    public function anchorHold(int $envelopeId): ?string
    {
        return $this->anchors->holdReason($envelopeId);
    }

    /**
     * @throws LegalHoldActive
     */
    public function assertNotHeld(Envelope $envelope): void
    {
        if ($this->hasOwnHold($envelope)) {
            throw LegalHoldActive::forEnvelope($envelope->public_id, $envelope->legal_hold_reason);
        }

        $anchorHold = $this->anchorHold((int) $envelope->getKey());

        if ($anchorHold !== null) {
            throw LegalHoldActive::throughAnchor($envelope->public_id, $anchorHold);
        }
    }

    private function hasOwnHold(Envelope $envelope): bool
    {
        return $envelope->legal_hold_at !== null;
    }

    /**
     * @param  string|null  $placedBy  A short actor label stored on the row so a listing can
     *                                 show who held it without joining the audit table. The
     *                                 authoritative actor is on the audit event.
     *
     * @throws RetentionRefused When a hold is already in place, the reason is empty, or the blob
     *                          purge has already begun destroying the envelope's bytes.
     */
    public function place(Envelope $envelope, string $reason, AuditActor $actor, ?string $placedBy = null): Envelope
    {
        $reason = $this->normalizeReason($reason);

        return $this->db->transaction(function () use ($envelope, $reason, $actor, $placedBy): Envelope {
            $locked = $this->lock($envelope);
            $this->assertPlaceable($locked);

            $placedAt = CarbonImmutable::now();
            $heldBy = $placedBy ?? $actor->label;

            // Re-states what was just checked, so it holds where the lock compiles to nothing:
            // a purge decision or another hold that slipped in between finds no row to update.
            $placed = $this->db->table('envelopes')
                ->where('id', $locked->getKey())
                ->whereNull('legal_hold_at')
                ->whereNull('purge_decided_at')
                ->update([
                    'legal_hold_at' => $placedAt->toDateTimeString(),
                    'legal_hold_reason' => $reason,
                    'legal_hold_by' => $heldBy,
                    'updated_at' => $placedAt->toDateTimeString(),
                ]);

            if ($placed !== 1) {
                $this->assertPlaceable($this->lock($envelope));

                throw new RetentionRefused(sprintf('Envelope %s changed while the hold was being placed; try again.', $envelope->public_id));
            }

            $envelope->setRawAttributes($this->lock($envelope)->getAttributes(), true);

            $this->audit->record($actor, self::PLACED, $envelope, [
                'envelope' => $envelope->public_id,
                'workspace_id' => $envelope->workspace_id,
                'state' => $envelope->state->value,
                'reason' => $reason,
                'held_by' => $envelope->legal_hold_by,
                'placed_at' => $placedAt->toIso8601String(),
            ]);

            return $envelope;
        });
    }

    /**
     * @throws RetentionRefused When no hold is in place, or the reason is empty.
     */
    public function release(Envelope $envelope, string $reason, AuditActor $actor): Envelope
    {
        $reason = $this->normalizeReason($reason);

        return $this->db->transaction(function () use ($envelope, $reason, $actor): Envelope {
            $locked = $this->lock($envelope);

            if (! $this->hasOwnHold($locked)) {
                $this->anchors->lockFor((int) $locked->getKey());
                $anchorHold = $this->anchorHold((int) $locked->getKey());

                // Saying "not under legal hold" to somebody looking at a held envelope would be
                // read as "it is free", which it is not: the hold belongs to something else and
                // is released there.
                throw new RetentionRefused($anchorHold === null
                    ? sprintf('Envelope %s is not under legal hold, so there is nothing to release.', $envelope->public_id)
                    : sprintf(
                        'Envelope %s has no hold of its own to release. It is held because %s; release that hold instead.',
                        $envelope->public_id,
                        $anchorHold,
                    ));
            }

            $heldSince = $locked->legal_hold_at;
            $heldReason = $locked->legal_hold_reason;
            $heldBy = $locked->legal_hold_by;
            $releasedAt = CarbonImmutable::now();

            $released = $this->db->table('envelopes')
                ->where('id', $locked->getKey())
                ->whereNotNull('legal_hold_at')
                ->update([
                    'legal_hold_at' => null,
                    'legal_hold_reason' => null,
                    'legal_hold_by' => null,
                    'updated_at' => $releasedAt->toDateTimeString(),
                ]);

            if ($released !== 1) {
                throw new RetentionRefused(sprintf('Envelope %s was released by somebody else while this release was being made.', $envelope->public_id));
            }

            $envelope->setRawAttributes($this->lock($envelope)->getAttributes(), true);

            // Everything the cleared columns held is copied into the event, because clearing
            // them is the only place that information goes: the row no longer knows that the
            // envelope was ever held, and this is the record that it was.
            $this->audit->record($actor, self::RELEASED, $envelope, [
                'envelope' => $envelope->public_id,
                'workspace_id' => $envelope->workspace_id,
                'state' => $envelope->state->value,
                'reason' => $reason,
                'held_since' => $heldSince?->toIso8601String(),
                'held_reason' => $heldReason,
                'held_by' => $heldBy,
                'released_at' => $releasedAt->toIso8601String(),
            ]);

            return $envelope;
        });
    }

    /**
     * Of these envelopes, the ones whose bytes the blob purge has committed to destroying, by
     * public id, with when it decided. A hold placed on something they belong to (a contract)
     * cannot preserve them and says so.
     *
     * A plain read, by design: a caller holding an anchor's lock reads after the purge that held
     * the same lock committed, and taking envelope locks from there would invert the lock order.
     *
     * @param  list<int>  $envelopeIds
     * @return array<string, string> Public id => decision time, ISO 8601.
     */
    public function destructionBegunAmong(array $envelopeIds): array
    {
        if ($envelopeIds === []) {
            return [];
        }

        $begun = [];

        foreach ($this->db->table('envelopes')
            ->whereIn('id', $envelopeIds)
            ->whereNotNull('purge_decided_at')
            ->orderBy('id')
            ->get(['public_id', 'purge_decided_at']) as $row) {
            $begun[(string) $row->public_id] = CarbonImmutable::parse((string) $row->purge_decided_at)->toIso8601String();
        }

        return $begun;
    }

    /**
     * The envelope's row, locked, including a soft-deleted one: an agreement retention has
     * already removed is exactly the one a hold is placed on during the grace period.
     */
    private function lock(Envelope $envelope): Envelope
    {
        return Envelope::query()->withTrashed()->whereKey($envelope->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws RetentionRefused
     */
    private function assertPlaceable(Envelope $locked): void
    {
        if ($locked->purge_decided_at !== null) {
            throw RetentionRefused::destructionBegun($locked->public_id, $locked->purge_decided_at->toIso8601String());
        }

        if ($this->hasOwnHold($locked)) {
            throw new RetentionRefused(sprintf(
                'Envelope %s has been under legal hold since %s (%s). Release it before placing a new '
                .'hold; overwriting the existing one would destroy the record of when preservation '
                .'was first required.',
                $locked->public_id,
                $locked->legal_hold_at?->toIso8601String() ?? 'an unrecorded time',
                $locked->legal_hold_reason ?? 'no reason recorded',
            ));
        }
    }

    /**
     * @throws RetentionRefused
     */
    private function normalizeReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RetentionRefused(
                'A legal hold needs a reason. An unexplained hold is one the next operator cannot '
                .'safely release, and an unexplained release is one nobody can distinguish from a '
                .'mistake.',
            );
        }

        return mb_substr($reason, 0, self::MAX_REASON_LENGTH);
    }
}

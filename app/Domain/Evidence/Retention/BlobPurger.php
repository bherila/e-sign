<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention;

use App\Domain\Evidence\Contracts\RetentionAnchors;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * The second half of executed-document retention: removing the bytes, once the decision has
 * had time to be wrong.
 *
 * ## Why the bytes are not removed in the first pass
 *
 * Because the first pass is where the mistake happens. A misconfigured
 * `executed_documents_days`, a clock that is wrong, a policy set to 30 when 3000 was meant —
 * each of those is a single edit, and each would destroy every executed agreement on the
 * instance in one command. Soft-deleting the envelope first makes that edit *reversible*
 * for `purge_grace_days`, and the audit event the first pass writes names every digest
 * scheduled to go, so an operator reading the trail during the grace window can see exactly
 * what is about to be destroyed and clear `deleted_at` if it is not what they meant.
 *
 * ## What selects an object
 *
 * A soft-deleted envelope row, soft-deleted for longer than the grace period. Nothing else:
 *
 *  - **Never prefix age.** docs/HANDOFF.md section 12 forbids garbage-collecting completed
 *    evidence by prefix age, and an artifact key contains the envelope's ULID rather than a
 *    date, so age of a prefix is not even available to be misused here.
 *  - **Never a soft-deleted `documents` row.** A document can be soft-deleted by an ordinary
 *    user action, and docs/BLOB_STORAGE.md is explicit that a soft delete is meant to be
 *    reversible — destroying the bytes would make it permanent. This class never reads
 *    `documents` at all; uploaded originals are only ever removed by the abandoned-draft
 *    pass, which excludes a soft-deleted row from its plan *and* re-checks the exclusion at
 *    the moment it deletes, so the rows and the bytes always go together or not at all
 *    ({@see RetentionSweeper}, and docs/security/review-2026-09.md finding B-3).
 *  - **Never a held envelope.** Re-checked here as well as in the sweep, because the grace
 *    period is long enough for a hold to arrive during it. That is the whole point of the
 *    grace period.
 *  - **Never an envelope an anchor retains again.** An executed envelope that belongs to a
 *    contract is swept once the contract has been over for the executed-documents window
 *    ({@see RetentionAnchors}). If the contract's terms are corrected during the grace period
 *    so that it is back in force, or ended more recently than that, the decision the sweep
 *    made no longer holds, and the bytes stay. Asked both when the plan is made and again
 *    just before the delete, like the hold.
 *
 * ## Deciding, then destroying
 *
 * Destroying bytes is irreversible and a hold or a correction can arrive at any moment, so the
 * purge of each envelope is two steps (docs/operations/retention.md, "How retention and
 * preservation are serialized"):
 *
 *  1. **Decide, under the locks.** In one transaction: lock the envelope's row, then the rows
 *     of the contracts it belongs to in id order ({@see RetentionAnchors::lockFor()}); re-check
 *     every predicate against those rows; and record the decision in `purge_decided_at` with a
 *     conditional update that re-states them all, so it holds even where the locks compile to
 *     nothing. Holds ({@see LegalHold}, the contract's), corrections that move a contract's end,
 *     and a send all take the same rows, so each one either committed before the decision and
 *     is seen, or waits and finds the decision made.
 *  2. **Destroy, outside the transaction.** Object deletes are not transactional and can be
 *     slow, so they run after the decision has committed. A crash part-way leaves
 *     `purge_decided_at` set and `purge_completed_at` not; the next run plans the envelope
 *     again and *resumes* — it does not re-decide, so a hold or a correction that arrived after
 *     the decision cannot make bytes that are already half gone look eligible to keep. Once
 *     every object is gone `purge_completed_at` is set and the envelope is not planned again. A hold placed after the decision is
 *     refused with the time destruction began rather than reporting a preservation it cannot
 *     deliver.
 *
 * What eligibility is *not* is a record that retention made the decision. It is inferred
 * from `deleted_at` alone, and nothing else in the application writes that column today —
 * `Envelope::$fillable` excludes it and no route or job deletes an envelope. So the safety
 * property the runbook rests on, that executed agreements are never destroyed until an
 * operator configures a reviewed window, lives in {@see RetentionSweeper} and not here: a
 * second writer of `envelopes.deleted_at` would inherit "destroy this agreement's bytes in
 * thirty days" without one. That is a known residual rather than an oversight
 * (docs/security/review-2026-09.md finding B-4); fixing it properly means a
 * `retention_scheduled_at` column, which is a schema change and not a docblock.
 *
 * ## What survives
 *
 * The `artifacts` rows. They refuse updates and deletes, so after a purge the row still
 * records the kind, the digest, the byte length, the seal key id, the seal certificate
 * digest, and the validation report of an agreement whose bytes are gone. That is
 * deliberate: retention destroys the document, not the evidence that there was one. It is
 * also why `esign:artifacts:verify` and the restore drill skip the artifacts of an envelope
 * whose purge has been *decided* — bytes removed on purpose are not an integrity failure — and
 * why they still read a soft-deleted envelope's until then: soft deletion alone removes nothing
 * (`Inventory\PublishedArtifactRule`).
 */
final readonly class BlobPurger
{
    public const PURGED = 'retention.artifact_blobs.purged';

    public const PURGE_DECIDED = 'retention.artifact_blobs.purge_decided';

    private const DECIDED = 'decided';

    private const RESTORED = 'restored';

    private const HELD = 'held';

    private const RETAINED = 'retained';

    public function __construct(
        private ConnectionInterface $db,
        private ArtifactStore $store,
        private AuditRecorder $audit,
        private LegalHold $legalHold,
        private RetentionAnchors $anchors,
    ) {}

    /**
     * Envelopes whose bytes are eligible, with the objects that would go, and those whose
     * destruction was decided by an earlier run that did not finish.
     *
     * @return list<array{envelope_id: int, envelope: string, deleted_at: string|null, held: bool, retained: string|null, executed_cutoff: string|null, grace_cutoff: string, decided_at: string|null, objects: list<array{artifact: string, kind: string, sha256: string, disk: string, path: string}>}>
     */
    public function plan(RetentionPolicy $policy, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $policy->purgeGraceCutoff($now);
        $executedCutoff = $policy->executedDocumentsCutoff($now);

        // Through the query builder, so the envelope soft-delete scope — which would hide
        // every row this pass is about — is not in the way. An envelope whose destruction an
        // earlier run decided and did not finish is planned whatever it looks like now: that run
        // committed to it, and this one finishes it. A finished one is never planned again.
        $envelopes = $this->db->table('envelopes')
            ->whereNull('purge_completed_at')
            ->where(fn ($query) => $query
                ->where(fn ($eligible) => $eligible->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff))
                ->orWhereNotNull('purge_decided_at'))
            ->orderBy('id')
            ->get(['id', 'public_id', 'deleted_at', 'legal_hold_at', 'purge_decided_at']);

        if ($envelopes->isEmpty()) {
            return [];
        }

        $artifacts = $this->db->table('artifacts')
            ->whereIn('envelope_id', $envelopes->pluck('id')->all())
            ->orderBy('id')
            ->get(['envelope_id', 'public_id', 'kind', 'sha256', 'disk', 'path'])
            ->groupBy('envelope_id');

        $planned = [];

        foreach ($envelopes as $envelope) {
            $objects = [];

            foreach ($artifacts->get((int) $envelope->id, collect()) as $artifact) {
                $objects[] = [
                    'artifact' => (string) $artifact->public_id,
                    'kind' => (string) $artifact->kind,
                    'sha256' => (string) $artifact->sha256,
                    'disk' => (string) $artifact->disk,
                    'path' => (string) $artifact->path,
                ];
            }

            $decidedAt = $envelope->purge_decided_at === null
                ? null
                : CarbonImmutable::parse((string) $envelope->purge_decided_at)->toIso8601String();

            $planned[] = [
                'envelope_id' => (int) $envelope->id,
                'envelope' => (string) $envelope->public_id,
                'deleted_at' => $envelope->deleted_at === null ? null : (string) $envelope->deleted_at,
                // Neither a hold nor a contract can stop a destruction already decided, so a
                // decided envelope is reported as neither: it is reported as resuming.
                'held' => $decidedAt === null && ($envelope->legal_hold_at !== null
                    || $this->legalHold->anchorHold((int) $envelope->id) !== null),
                'retained' => $decidedAt === null
                    ? $this->anchors->retentionReason((int) $envelope->id, self::anchorCutoff($executedCutoff))
                    : null,
                'executed_cutoff' => $executedCutoff?->toDateTimeString(),
                'grace_cutoff' => $cutoff->toDateTimeString(),
                'decided_at' => $decidedAt,
                'objects' => $objects,
            ];
        }

        return $planned;
    }

    /**
     * Decide, then remove the objects the plan named.
     *
     * @param  list<array{envelope_id: int, envelope: string, deleted_at: string|null, held: bool, retained: string|null, executed_cutoff: string|null, grace_cutoff: string, decided_at: string|null, objects: list<array{artifact: string, kind: string, sha256: string, disk: string, path: string}>}>  $planned
     * @return array{purged: int, already_gone: int, failed: int, held_skipped: int, retained_skipped: int, envelopes: int}
     */
    public function purge(array $planned, AuditActor $actor): array
    {
        $purged = 0;
        $alreadyGone = 0;
        $failed = 0;
        $heldSkipped = 0;
        $retainedSkipped = 0;
        $envelopes = 0;

        foreach ($planned as $entry) {
            $verdict = $this->decide($entry, $actor);

            if ($verdict === self::RESTORED) {
                // Restored during the grace window, which is exactly what the window is
                // for. Its bytes are not this command's business any more.
                continue;
            }

            if ($verdict === self::HELD) {
                $heldSkipped++;

                continue;
            }

            if ($verdict === self::RETAINED) {
                // An anchor keeps it again: a contract corrected back into force, or one that
                // ended more recently, since the sweep removed it.
                $retainedSkipped++;

                continue;
            }

            $removed = [];
            $left = 0;

            foreach ($entry['objects'] as $object) {
                try {
                    if (! $this->store->exists($object['disk'], $object['path'])) {
                        $alreadyGone++;

                        continue;
                    }

                    $this->store->delete($object['disk'], $object['path']);
                    $purged++;
                    $removed[] = [
                        'artifact' => $object['artifact'],
                        'kind' => $object['kind'],
                        'sha256' => $object['sha256'],
                    ];
                } catch (ArtifactStorageException) {
                    // Left in place, counted, and reported. The row still names it and the
                    // decision stands, so a re-run will try again; nothing is lost by failing here.
                    $failed++;
                    $left++;
                }
            }

            if ($left === 0) {
                // Finished: every object the decision named is gone, so no later run plans it.
                $this->db->table('envelopes')
                    ->where('id', $entry['envelope_id'])
                    ->whereNotNull('purge_decided_at')
                    ->whereNull('purge_completed_at')
                    ->update(['purge_completed_at' => CarbonImmutable::now()->toDateTimeString()]);
            }

            if ($removed !== []) {
                $envelopes++;

                $this->audit->record($actor, self::PURGED, Envelope::query()->withTrashed()->find($entry['envelope_id']), [
                    'envelope' => $entry['envelope'],
                    'soft_deleted_at' => $entry['deleted_at'],
                    // The digests whose bytes are now gone. The artifacts rows still hold
                    // these values and are immutable, so this event is a second, actor-
                    // attributed record of what was destroyed and when.
                    'purged_digests' => $removed,
                    'purged_count' => count($removed),
                ]);
            }
        }

        return [
            'purged' => $purged,
            'already_gone' => $alreadyGone,
            'failed' => $failed,
            'held_skipped' => $heldSkipped,
            'retained_skipped' => $retainedSkipped,
            'envelopes' => $envelopes,
        ];
    }

    /**
     * Step 1: under the envelope's lock and then its anchors', re-check everything and record
     * the decision, or say why not. Nothing irreversible happens here.
     *
     * @param  array{envelope_id: int, envelope: string, deleted_at: string|null, executed_cutoff: string|null, grace_cutoff: string, objects: list<array{artifact: string, kind: string, sha256: string, disk: string, path: string}>}  $entry
     * @return self::DECIDED|self::RESTORED|self::HELD|self::RETAINED
     */
    private function decide(array $entry, AuditActor $actor): string
    {
        $id = $entry['envelope_id'];
        $executedCutoff = $entry['executed_cutoff'] === null ? null : CarbonImmutable::parse($entry['executed_cutoff']);
        $anchorCutoff = self::anchorCutoff($executedCutoff);
        $graceCutoff = $entry['grace_cutoff'];

        return $this->db->transaction(function () use ($id, $entry, $anchorCutoff, $graceCutoff, $actor): string {
            // The envelope first, then its anchors: the protocol's lock order.
            $row = $this->lockedRow($id);

            if ($row === null) {
                return self::RESTORED;
            }

            if ($row->purge_decided_at !== null) {
                // An earlier run decided and did not finish. The decision stands.
                return self::DECIDED;
            }

            if ($row->deleted_at === null) {
                return self::RESTORED;
            }

            $this->anchors->lockFor($id);

            $verdict = $this->whyKept($row, $anchorCutoff);

            if ($verdict !== null) {
                return $verdict;
            }

            $decidedAt = CarbonImmutable::now();

            // Every predicate again, in the statement that records the decision. Under the locks
            // this cannot fail; where locks compile to nothing it is the whole guard, and a hold
            // or a correction that slipped in between leaves no row to update.
            $decided = $this->anchors->whereReleased(
                $this->db->table('envelopes')
                    ->where('id', $id)
                    ->whereNotNull('deleted_at')
                    ->where('deleted_at', '<', $graceCutoff)
                    ->whereNull('legal_hold_at')
                    ->whereNull('purge_decided_at'),
                $anchorCutoff,
            )->update(['purge_decided_at' => $decidedAt->toDateTimeString()]);

            if ($decided !== 1) {
                $row = $this->lockedRow($id);

                if ($row === null || $row->deleted_at === null) {
                    return self::RESTORED;
                }

                // Something changed between the re-check and the write; whatever it was, the
                // envelope is not decided, so it is kept and a later run looks again.
                return $this->whyKept($row, $anchorCutoff) ?? self::RETAINED;
            }

            $this->audit->record($actor, self::PURGE_DECIDED, Envelope::query()->withTrashed()->find($id), [
                'envelope' => $entry['envelope'],
                'soft_deleted_at' => $entry['deleted_at'],
                'decided_at' => $decidedAt->toIso8601String(),
                // Named before the first delete, so the trail says what was committed to even
                // if the run then stops part-way.
                'objects' => array_map(static fn (array $object): array => [
                    'artifact' => $object['artifact'],
                    'kind' => $object['kind'],
                    'sha256' => $object['sha256'],
                ], $entry['objects']),
            ]);

            return self::DECIDED;
        });
    }

    /**
     * @return self::HELD|self::RETAINED|null
     */
    private function whyKept(stdClass $row, CarbonImmutable $anchorCutoff): ?string
    {
        if ($row->legal_hold_at !== null || $this->anchors->holdReason((int) $row->id) !== null) {
            return self::HELD;
        }

        if ($this->anchors->retentionReason((int) $row->id, $anchorCutoff) !== null) {
            return self::RETAINED;
        }

        return null;
    }

    private function lockedRow(int $id): ?stdClass
    {
        /** @var stdClass|null $row */
        $row = $this->db->table('envelopes')
            ->where('id', $id)
            ->lockForUpdate()
            ->first(['id', 'deleted_at', 'legal_hold_at', 'purge_decided_at']);

        return $row;
    }

    /**
     * The cutoff an anchor is asked about. With no executed-documents window configured,
     * nothing anchored is released, so every anchor that has an envelope keeps it: the
     * earliest possible cutoff makes any end date fall inside the window.
     */
    private static function anchorCutoff(?CarbonImmutable $executedCutoff): CarbonImmutable
    {
        return $executedCutoff ?? CarbonImmutable::createFromTimestampUTC(0);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention;

use App\Domain\Evidence\Contracts\RetentionAnchors;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Preparation\Documents\DocumentBlobStore;
use App\Domain\Preparation\Documents\DocumentStorageException;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * The three retention policies, planned in one pass and applied in another.
 *
 * ## Why one class and not three commands
 *
 * The policies are separate (docs/HANDOFF.md section 12) but the *safety rules* are shared,
 * and duplicating them three times is how one of the copies ends up missing one:
 *
 *  1. **Nothing is selected by prefix age.** Every candidate is chosen by set membership
 *     against the rows that could reference it, exactly as docs/BLOB_STORAGE.md requires,
 *     and age is a second filter on that set. "Old" is never on its own a reason to delete.
 *  2. **A legal hold excludes an envelope from every pass**, and the exclusion is counted
 *     and reported. A sweep that quietly skipped held agreements would be indistinguishable
 *     from one that deleted them.
 *  3. **Reference queries read through the query builder**, never Eloquent. The soft-delete
 *     scope on `documents` and now on `envelopes` would hide a row that is still protecting
 *     its bytes and condemn them — the failure docs/BLOB_STORAGE.md calls out by name.
 *  4. **Rows are deleted before bytes.** The reverse order can leave a row pointing at an
 *     object that is not there, which is a document lost. This order can leave an object no
 *     row points at, which is a re-run away from tidy.
 *  5. **Every deletion re-checks its own predicates at the moment it runs.** The plan is
 *     printed to a human first, and a hold can arrive in between. "The moment it runs" means
 *     inside the deleting transaction, under the envelope's row lock and then its contracts'
 *     (docs/operations/retention.md, "How retention and preservation are serialized"): a
 *     check made before the transaction opens is a check a send or a hold can commit behind.
 *
 * ## The three passes
 *
 * **Authentication rows.** `auth_audit_log` belongs to auth-laravel and holds login,
 * passkey, and 2FA events. No attestation, digest, or artifact depends on one, which is why
 * this is the only pass with a finite default window.
 *
 * **Abandoned drafts.** An envelope in `draft` with a null `sent_at` went to nobody, so
 * there is nothing to prove about it. Alongside it, an uploaded document that neither an
 * envelope nor a template version references is a PDF sitting on a private disk for no
 * reason. Both are hard-deleted, rows and bytes: a draft is not evidence.
 *
 * A draft that somehow carries an attestation or a published artifact is skipped regardless
 * of its state. That combination should be impossible, and "impossible, therefore delete
 * it" is not a trade this class is willing to make.
 *
 * **Executed agreements.** Only when an operator has set `executed_documents_days`; the
 * shipped default is null and means never. Deletion is a soft delete of the envelope plus
 * an audit event naming every artifact digest scheduled to go, and the bytes are removed
 * later by {@see BlobPurger} once the grace period has passed. The `artifacts` rows are
 * never touched — the model refuses updates and deletes — so what survives is the record
 * that an agreement existed, its digests, and which seal material signed it. What is
 * destroyed is the document, not the evidence that there was one.
 *
 * An executed envelope that belongs to a contract is anchored ({@see RetentionAnchors}): it is
 * never a candidate while the contract has not ended, its window counts from the contract's
 * end rather than from its own completion, and a legal hold on the contract excludes it like
 * one on the envelope. Envelopes that belong to no contract are selected exactly as before.
 */
final readonly class RetentionSweeper
{
    public const EXECUTED_DELETED = 'retention.executed_envelope.deleted';

    public const ABANDONED_DELETED = 'retention.abandoned_drafts.deleted';

    public const AUTH_LOGS_DELETED = 'retention.auth_logs.deleted';

    /**
     * Rows deleted per statement in the authentication-log pass.
     *
     * Chunked rather than one `DELETE`, because the first sweep on a deployment that has
     * been running for years can match millions of rows, and a single statement of that
     * size holds locks long enough to matter on MySQL and to time out on shared hosting.
     */
    private const AUTH_LOG_CHUNK = 1_000;

    public function __construct(
        private ConnectionInterface $db,
        private Repository $config,
        private AuditRecorder $audit,
        private LegalHold $legalHold,
        private DocumentBlobStore $documents,
        private RetentionAnchors $anchors,
    ) {}

    /**
     * What a sweep would delete, right now, under the configured policies.
     *
     * Read-only. Nothing here writes, and nothing here reads an object's bytes: the plan is
     * built entirely from rows.
     */
    public function plan(RetentionPolicy $policy, ?CarbonImmutable $now = null): RetentionPlan
    {
        $now ??= CarbonImmutable::now();
        $held = 0;
        $anchored = 0;

        [$authLogRows, $authLogTablePresent] = $this->planAuthLogs($policy, $now);
        $abandoned = $this->planAbandonedEnvelopes($policy, $now, $held);
        $documents = $this->planUnreferencedDocuments($policy, $now);
        $executed = $this->planExecutedEnvelopes($policy, $now, $held, $anchored);

        return new RetentionPlan(
            authLogRows: $authLogRows,
            abandonedEnvelopes: $abandoned,
            unreferencedDocuments: $documents,
            executedEnvelopes: $executed,
            executedPolicyConfigured: $policy->deletesExecutedDocuments(),
            heldEnvelopesExcluded: $held,
            authLogTablePresent: $authLogTablePresent,
            anchoredEnvelopesRetained: $anchored,
        );
    }

    /**
     * Delete exactly what the plan named, re-checking each row's predicates as it goes.
     */
    public function apply(
        RetentionPlan $plan,
        RetentionPolicy $policy,
        AuditActor $actor,
        ?CarbonImmutable $now = null,
    ): RetentionOutcome {
        $now ??= CarbonImmutable::now();
        $skipped = [];

        $authLogsDeleted = $this->applyAuthLogs($plan, $policy, $actor, $now);
        $abandonedEnvelopes = $this->applyAbandonedEnvelopes($plan, $skipped);
        [$documentsDeleted, $objectsDeleted, $objectsFailed] = $this->applyUnreferencedDocuments($plan, $skipped);
        $executed = $this->applyExecutedEnvelopes($plan, $policy, $actor, $now, $skipped);

        if ($abandonedEnvelopes > 0 || $documentsDeleted > 0) {
            $this->audit->record($actor, self::ABANDONED_DELETED, null, [
                'envelopes' => $abandonedEnvelopes,
                'documents' => $documentsDeleted,
                'objects_deleted' => $objectsDeleted,
                'objects_missing_or_failed' => $objectsFailed,
                'swept_at' => $now->toIso8601String(),
            ]);
        }

        return new RetentionOutcome(
            authLogRowsDeleted: $authLogsDeleted,
            abandonedEnvelopesDeleted: $abandonedEnvelopes,
            unreferencedDocumentsDeleted: $documentsDeleted,
            objectsDeleted: $objectsDeleted,
            objectsFailed: $objectsFailed,
            executedEnvelopesSoftDeleted: $executed,
            skipped: $skipped,
        );
    }

    /** @return array{0: int, 1: bool} Row count, and whether the table is installed at all. */
    private function planAuthLogs(RetentionPolicy $policy, CarbonImmutable $now): array
    {
        $table = $this->authLogTable();

        if (! $this->db->getSchemaBuilder()->hasTable($table)) {
            return [0, false];
        }

        $count = $this->db->table($table)
            ->where('created_at', '<', $policy->authLogsCutoff($now))
            ->count();

        return [$count, true];
    }

    /**
     * @param  int  $held  Incremented by the number of held envelopes this pass excluded.
     * @return list<array{id: int, public_id: string, workspace_id: int, title: string, created_at: string|null}>
     */
    private function planAbandonedEnvelopes(RetentionPolicy $policy, CarbonImmutable $now, int &$held): array
    {
        $cutoff = $policy->abandonedDraftsCutoff($now);

        $held += $this->abandonedCandidates($cutoff)
            ->whereNotNull('legal_hold_at')
            ->count();

        $rows = $this->abandonedCandidates($cutoff)
            ->whereNull('legal_hold_at')
            ->orderBy('id')
            ->get(['id', 'public_id', 'workspace_id', 'title', 'created_at']);

        return $rows->map(static fn (stdClass $row): array => [
            'id' => (int) $row->id,
            'public_id' => (string) $row->public_id,
            'workspace_id' => (int) $row->workspace_id,
            'title' => (string) $row->title,
            'created_at' => $row->created_at === null ? null : (string) $row->created_at,
        ])->all();
    }

    /**
     * Drafts old enough to sweep, with the two impossible-but-checked exclusions.
     *
     * Through the query builder, so the envelope soft-delete scope cannot hide an
     * already-swept row and make it look sweepable a second time.
     *
     * @return Builder
     */
    private function abandonedCandidates(CarbonImmutable $cutoff)
    {
        return $this->db->table('envelopes')
            ->where('state', EnvelopeState::Draft->value)
            ->whereNull('sent_at')
            ->whereNull('deleted_at')
            ->where('created_at', '<', $cutoff)
            // A draft cannot have either. If one does, something is wrong in a way that
            // deleting the row would destroy the evidence of.
            ->whereNotExists(fn ($query) => $query->from('recipient_attestations')
                ->whereColumn('recipient_attestations.envelope_id', 'envelopes.id'))
            ->whereNotExists(fn ($query) => $query->from('artifacts')
                ->whereColumn('artifacts.envelope_id', 'envelopes.id'));
    }

    /**
     * @return list<array{id: int, public_id: string, title: string, objects: list<array{disk: string, path: string}>}>
     */
    private function planUnreferencedDocuments(RetentionPolicy $policy, CarbonImmutable $now): array
    {
        $cutoff = $policy->abandonedDraftsCutoff($now);

        // "No revision of this document is named by an envelope, and none is named by a
        // template version." Correlated subqueries rather than plucking every referenced
        // revision id into PHP: on a mature deployment that list is the whole table, and an
        // IN clause of that size is both slow and, past the engine's placeholder limit, an
        // error at exactly the moment there is most to protect.
        //
        // `envelopes` is read through the query builder and therefore includes soft-deleted
        // rows, deliberately: retention soft-deletes an envelope and removes its bytes only
        // after the grace period, so a soft-deleted envelope is still protecting the
        // revision it was built from (docs/BLOB_STORAGE.md, "soft-deleted rows still count").
        $candidates = $this->db->table('documents')
            // A soft-deleted document is a reversible action, and hard-deleting its rows and
            // bytes would make it permanent. The sibling abandoned-drafts query has always
            // excluded them; this one did not, so the first "delete document" button in the
            // UI would have turned an undo into destruction on the next sweep
            // (docs/security/review-2026-09.md finding B-3; docs/BLOB_STORAGE.md, "reap blobs
            // only once the row is hard-deleted").
            ->whereNull('deleted_at')
            ->where('created_at', '<', $cutoff)
            ->whereNotExists(fn ($query) => $this->referencedRevisions($query->from('document_revisions')
                ->whereColumn('document_revisions.document_id', 'documents.id')))
            ->orderBy('id')
            ->get(['id', 'public_id', 'title', 'original_disk', 'original_path']);

        if ($candidates->isEmpty()) {
            return [];
        }

        $revisions = $this->db->table('document_revisions')
            ->whereIn('document_id', $candidates->pluck('id')->all())
            ->get(['document_id', 'disk', 'path'])
            ->groupBy('document_id');

        return $candidates->map(function (stdClass $document) use ($revisions): array {
            $objects = [[
                'disk' => (string) $document->original_disk,
                'path' => (string) $document->original_path,
            ]];

            foreach ($revisions->get((int) $document->id, collect()) as $revision) {
                $objects[] = ['disk' => (string) $revision->disk, 'path' => (string) $revision->path];
            }

            $unique = [];

            foreach ($objects as $object) {
                $unique[$object['disk'].':'.$object['path']] = $object;
            }

            return [
                'id' => (int) $document->id,
                'public_id' => (string) $document->public_id,
                'title' => (string) $document->title,
                'objects' => array_values($unique),
            ];
        })->all();
    }

    /**
     * @param  int  $held  Incremented by the number of held envelopes this pass excluded,
     *                     whether the hold is the envelope's own or its contract's.
     * @param  int  $anchored  Incremented by the number of unheld envelopes a contract keeps.
     * @return list<array{id: int, public_id: string, workspace_id: int, title: string, completed_at: string|null, artifacts: list<array{public_id: string, kind: string, sha256: string, bytes: int}>}>
     */
    private function planExecutedEnvelopes(RetentionPolicy $policy, CarbonImmutable $now, int &$held, int &$anchored): array
    {
        $cutoff = $policy->executedDocumentsCutoff($now);

        // The shipped default. No operator has reviewed a window, so there is no window,
        // and this pass does not exist.
        if ($cutoff === null) {
            return [];
        }

        $ownHolds = $this->executedCandidates($cutoff)->whereNotNull('legal_hold_at')->count();
        $unheld = $this->executedCandidates($cutoff)->whereNull('legal_hold_at')->count();
        $anchorHolds = $this->anchors->whereHeld($this->executedCandidates($cutoff)->whereNull('legal_hold_at'))->count();

        // Released means: no contract keeps it past the cutoff and no contract holds it. An
        // envelope that belongs to no contract is released by definition, so this is the
        // pre-contract query for every such envelope.
        $rows = $this->anchors->whereReleased($this->executedCandidates($cutoff)->whereNull('legal_hold_at'), $cutoff)
            ->orderBy('id')
            ->get(['id', 'public_id', 'workspace_id', 'title', 'completed_at']);

        $held += $ownHolds + $anchorHolds;
        $anchored += max(0, $unheld - $anchorHolds - $rows->count());

        if ($rows->isEmpty()) {
            return [];
        }

        $artifacts = $this->db->table('artifacts')
            ->whereIn('envelope_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get(['envelope_id', 'public_id', 'kind', 'sha256', 'bytes'])
            ->groupBy('envelope_id');

        return $rows->map(static function (stdClass $row) use ($artifacts): array {
            $digests = [];

            foreach ($artifacts->get((int) $row->id, collect()) as $artifact) {
                $digests[] = [
                    'public_id' => (string) $artifact->public_id,
                    'kind' => (string) $artifact->kind,
                    'sha256' => (string) $artifact->sha256,
                    'bytes' => (int) $artifact->bytes,
                ];
            }

            return [
                'id' => (int) $row->id,
                'public_id' => (string) $row->public_id,
                'workspace_id' => (int) $row->workspace_id,
                'title' => (string) $row->title,
                'completed_at' => $row->completed_at === null ? null : (string) $row->completed_at,
                'artifacts' => $digests,
            ];
        })->all();
    }

    /**
     * @return Builder
     */
    private function executedCandidates(CarbonImmutable $cutoff)
    {
        return $this->db->table('envelopes')
            ->where('state', EnvelopeState::Completed->value)
            ->whereNull('deleted_at')
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $cutoff);
    }

    private function applyAuthLogs(
        RetentionPlan $plan,
        RetentionPolicy $policy,
        AuditActor $actor,
        CarbonImmutable $now,
    ): int {
        if (! $plan->authLogTablePresent || $plan->authLogRows === 0) {
            return 0;
        }

        $table = $this->authLogTable();
        $cutoff = $policy->authLogsCutoff($now);
        $deleted = 0;

        do {
            $batch = $this->db->table($table)
                ->where('created_at', '<', $cutoff)
                ->limit(self::AUTH_LOG_CHUNK)
                ->pluck('id')
                ->all();

            if ($batch === []) {
                break;
            }

            $deleted += $this->db->table($table)->whereIn('id', $batch)->delete();
        } while (count($batch) === self::AUTH_LOG_CHUNK);

        if ($deleted > 0) {
            $this->audit->record($actor, self::AUTH_LOGS_DELETED, null, [
                'rows' => $deleted,
                'older_than' => $cutoff->toIso8601String(),
                'retained_days' => $policy->authLogsDays,
            ]);
        }

        return $deleted;
    }

    /**
     * @param  list<string>  $skipped
     */
    private function applyAbandonedEnvelopes(RetentionPlan $plan, array &$skipped): int
    {
        $deleted = 0;

        foreach ($plan->abandonedEnvelopes as $planned) {
            // A cheap first look, outside any transaction, so a draft that has plainly moved on
            // costs no lock. It decides nothing: the same questions are asked again under the
            // lock below, because a send can commit between this read and the delete.
            $envelope = Envelope::query()->whereKey($planned['id'])->first();

            if ($envelope === null) {
                continue;
            }

            $refusal = $this->abandonedDraftRefusal($envelope, $planned['public_id']);

            if ($refusal !== null) {
                $skipped[] = $refusal;

                continue;
            }

            try {
                $this->db->transaction(function () use ($planned): void {
                    $id = $planned['id'];

                    // The envelope's row lock is the one send() takes, so from here a send has
                    // either committed, and is seen, or waits and then finds no envelope.
                    $locked = Envelope::query()->whereKey($id)->lockForUpdate()->first();

                    if ($locked === null) {
                        throw new RetentionRefused(sprintf('draft %s: it was deleted by somebody else', $planned['public_id']));
                    }

                    $this->anchors->lockFor($id);

                    $refusal = $this->abandonedDraftRefusal($locked, $planned['public_id']);

                    if ($refusal !== null) {
                        throw new RetentionRefused($refusal);
                    }

                    // Values first, then the rows they point at. Invitations, sessions, OTP
                    // challenges, and attestations cannot exist for a never-sent draft; they are
                    // deleted anyway so that one surprising row cannot abort the whole sweep
                    // with a foreign-key error two tables later.
                    $this->db->table('envelope_field_values')->where('envelope_id', $id)->delete();
                    $this->db->table('signing_otp_challenges')->where('envelope_id', $id)->delete();
                    $this->db->table('signing_sessions')->where('envelope_id', $id)->delete();
                    $this->db->table('recipient_invitations')->where('envelope_id', $id)->delete();
                    $this->db->table('envelope_recipients')->where('envelope_id', $id)->delete();
                    $this->db->table('envelope_documents')->where('envelope_id', $id)->delete();

                    // The draft's own predicates once more, in the statement that deletes it,
                    // so the guard holds where the lock compiles to nothing. Anything changed
                    // since the locked read — a send bumps the version — leaves no row, and the
                    // exception rolls every delete above back with it.
                    $gone = $this->db->table('envelopes')
                        ->where('id', $id)
                        ->where('version', $locked->version)
                        ->where('state', EnvelopeState::Draft->value)
                        ->whereNull('sent_at')
                        ->whereNull('deleted_at')
                        ->whereNull('legal_hold_at')
                        ->delete();

                    if ($gone !== 1) {
                        throw new RetentionRefused(sprintf(
                            'draft %s: it changed while it was being deleted, so nothing was',
                            $planned['public_id'],
                        ));
                    }
                });
            } catch (RetentionRefused $refusal) {
                $skipped[] = $refusal->getMessage();

                continue;
            }

            $deleted++;
        }

        return $deleted;
    }

    /** Why this envelope is no longer an abandoned draft, or null while it still is one. */
    private function abandonedDraftRefusal(Envelope $envelope, string $publicId): ?string
    {
        if ($this->legalHold->isHeld($envelope)) {
            return sprintf('draft %s: a legal hold was placed after the plan was made', $publicId);
        }

        if ($envelope->state !== EnvelopeState::Draft || $envelope->sent_at !== null || $envelope->deleted_at !== null) {
            return sprintf('draft %s: it left the draft state after the plan was made', $publicId);
        }

        // A draft cannot have either. If one does, something is wrong in a way that deleting
        // the row would destroy the evidence of.
        $evidence = $this->db->table('recipient_attestations')->where('envelope_id', $envelope->getKey())->exists()
            || $this->db->table('artifacts')->where('envelope_id', $envelope->getKey())->exists();

        if ($evidence) {
            return sprintf('draft %s: it carries an attestation or an artifact', $publicId);
        }

        return null;
    }

    /**
     * @param  list<string>  $skipped
     * @return array{0: int, 1: int, 2: int} Documents deleted, objects deleted, objects not removed.
     */
    private function applyUnreferencedDocuments(RetentionPlan $plan, array &$skipped): array
    {
        $documents = 0;
        $objectsDeleted = 0;
        $objectsFailed = 0;

        foreach ($plan->unreferencedDocuments as $planned) {
            // Rule 5, applied to this pass's *other* predicate. The plan excludes a
            // soft-deleted document, but a plan is printed to a human first and the "delete
            // document" the exclusion exists for can arrive while they are reading it. Row
            // and bytes both, so an undo that was available a second ago is not made
            // permanent by the run the operator then confirmed.
            $document = $this->db->table('documents')
                ->where('id', $planned['id'])
                ->first(['deleted_at']);

            if ($document === null) {
                continue;
            }

            if ($document->deleted_at !== null) {
                $skipped[] = sprintf(
                    'document %s: it was soft-deleted after the plan was made, and a soft delete is '
                    .'an undo rather than a destruction',
                    $planned['public_id'],
                );

                continue;
            }

            $stillUnreferenced = $this->referencedRevisions($this->db->table('document_revisions')
                ->where('document_id', $planned['id']))
                ->doesntExist();

            if (! $stillUnreferenced) {
                $skipped[] = sprintf(
                    'document %s: an envelope or template version started referencing it after the '
                    .'plan was made',
                    $planned['public_id'],
                );

                continue;
            }

            // Rows first, in one transaction. `document_revisions` refuses deletion through
            // its own model, which is correct for every other caller; retention is the one
            // reviewed path that may remove them, and it goes through the query builder
            // having already proved nothing references them.
            $this->db->transaction(function () use ($planned): void {
                $this->db->table('document_revisions')->where('document_id', $planned['id'])->delete();
                $this->db->table('documents')->where('id', $planned['id'])->delete();
            });

            $documents++;

            foreach ($planned['objects'] as $object) {
                try {
                    if ($this->documents->delete($object['disk'], $object['path'])) {
                        $objectsDeleted++;
                    } else {
                        $objectsFailed++;
                    }
                } catch (DocumentStorageException) {
                    // The rows are already gone, so nothing points at these bytes. They are
                    // an orphan for a later sweep rather than a lost document, which is
                    // precisely why the rows go first.
                    $objectsFailed++;
                }
            }
        }

        return [$documents, $objectsDeleted, $objectsFailed];
    }

    /**
     * @param  list<string>  $skipped
     */
    private function applyExecutedEnvelopes(
        RetentionPlan $plan,
        RetentionPolicy $policy,
        AuditActor $actor,
        CarbonImmutable $now,
        array &$skipped,
    ): int {
        $cutoff = $policy->executedDocumentsCutoff($now);

        if (! $plan->executedPolicyConfigured || $cutoff === null) {
            return 0;
        }

        $deleted = 0;

        foreach ($plan->executedEnvelopes as $planned) {
            // The audit event and the soft delete commit together. Either the trail says an
            // agreement was scheduled for destruction and it was, or neither happened. The
            // re-checks run inside the same transaction, under the envelope's lock and then its
            // contracts', so a hold or a correction cannot commit between them and the delete.
            // True when it was deleted, false when it is gone already, otherwise why it is kept.
            $outcome = $this->db->transaction(function () use ($planned, $actor, $cutoff): bool|string {
                $envelope = Envelope::query()->whereKey($planned['id'])->lockForUpdate()->first();

                if ($envelope === null) {
                    return false;
                }

                $this->anchors->lockFor((int) $envelope->getKey());

                if ($this->legalHold->isHeld($envelope)) {
                    return sprintf(
                        'executed envelope %s: a legal hold was placed after the plan was made',
                        $planned['public_id'],
                    );
                }

                if ($envelope->state !== EnvelopeState::Completed) {
                    return sprintf(
                        'executed envelope %s: it is no longer completed',
                        $planned['public_id'],
                    );
                }

                // A contract can start naming the envelope, or have its end moved, between the
                // plan and this row.
                $retainedBecause = $this->anchors->retentionReason((int) $envelope->getKey(), $cutoff);

                if ($retainedBecause !== null) {
                    return sprintf('executed envelope %s: %s', $planned['public_id'], $retainedBecause);
                }

                $this->audit->record($actor, self::EXECUTED_DELETED, $envelope, [
                    'envelope' => $planned['public_id'],
                    'workspace_id' => $planned['workspace_id'],
                    'title' => $planned['title'],
                    'completed_at' => $planned['completed_at'],
                    // Every digest that is scheduled to be destroyed, named here because
                    // after the blob purge this event is the only place they exist outside
                    // the immutable `artifacts` rows.
                    'artifact_digests' => $planned['artifacts'],
                    'artifact_count' => count($planned['artifacts']),
                    'blobs_purged_after_grace' => true,
                ]);

                $envelope->delete();

                return true;
            });

            if (is_string($outcome)) {
                $skipped[] = $outcome;
            } elseif ($outcome) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Narrow a `document_revisions` query to the revisions something still names: an
     * envelope's or template version's own revision, or a member of either's document set
     * (issue #163). The plan and the apply-time recheck share this, so they cannot disagree
     * about what "referenced" means.
     */
    private function referencedRevisions(Builder $revisions): Builder
    {
        return $revisions->where(fn (Builder $any) => $any
            ->whereExists(fn ($query) => $query->from('envelopes')
                ->whereColumn('envelopes.document_revision_id', 'document_revisions.id'))
            ->orWhereExists(fn ($query) => $query->from('template_versions')
                ->whereColumn('template_versions.document_revision_id', 'document_revisions.id'))
            ->orWhereExists(fn ($query) => $query->from('envelope_documents')
                ->whereColumn('envelope_documents.document_revision_id', 'document_revisions.id'))
            ->orWhereExists(fn ($query) => $query->from('template_version_documents')
                ->whereColumn('template_version_documents.document_revision_id', 'document_revisions.id')));
    }

    private function authLogTable(): string
    {
        $table = $this->config->get('bherila-auth.audit.table', 'auth_audit_log');

        return is_string($table) && $table !== '' ? $table : 'auth_audit_log';
    }
}

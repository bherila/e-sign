<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Delivery\Webhooks\TextRedactor;
use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Contracts\PdfSealer;
use App\Domain\Evidence\Contracts\SealIdentity;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;
use App\Domain\Evidence\Finalization\Exceptions\PublicationSuperseded;
use App\Domain\Evidence\Sealing\EvidenceBinding;
use App\Domain\Evidence\Sealing\Exceptions\SealFailedException;
use App\Domain\Evidence\Sealing\SealedArtifact;
use App\Domain\Evidence\Sealing\SealRequest;
use App\Domain\Evidence\Sealing\ValidationReport;
use App\Domain\Preparation\Contracts\DocumentReadUnavailable;
use App\Domain\Preparation\Documents\DocumentBlobStore;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Schema\FieldSchemaDocument;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Exceptions\SigningException;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The staged artifact publication of docs/ARCHITECTURE.md, in four steps and in one place.
 *
 * There is no cross-store transaction to be had: the database and the object store cannot
 * commit together, and pretending otherwise is how a system ends up with completed envelopes
 * whose PDF is missing, or with orphaned bytes nobody can account for. So the sequence is
 * arranged so that every possible crash point leaves a state that is either correct or
 * visibly incomplete, and never one that looks finished but is not.
 *
 * ```
 * 1. lock envelope ─ require finalizing ─ allocate generation ─ capture immutable input ─ run(started)
 *                                          (transaction commits; the lock is released)
 * 2. render ─ seal ─ validate ─ hash ─ upload ─ READ BACK and compare digests ─ run(rendered→uploaded)
 *                                          (no lock held; this is the slow part)
 * 3. lock envelope ─ re-check state, generation, and that nothing is published ─ insert artifact rows
 *    ─ markCompleted() ─ run(published)      (one transaction; the completion event is inside it)
 *
 * 4. any failure after step 1 ─ run(failed, redacted) ─ publish nothing
 *    ─ lock envelope ─ only if this run is still the newest and the envelope still finalizing:
 *      markFinalizationFailed()
 * ```
 *
 * ## Why each step is where it is
 *
 * **The input is captured under the lock (step 1)** so that everything rendered afterwards
 * describes one consistent instant. Re-reading a field value mid-render would let a
 * concurrent edit change the document between the seal and the publication.
 *
 * **The work happens outside the lock (step 2)** because sealing can involve a network round
 * trip to a timestamp authority, and holding a row lock across it would block every other
 * transition on the envelope — including the cancel that ought to be able to win the race.
 *
 * **Publication re-checks under a new lock (step 3).** By then the world may have moved:
 * another attempt may have published, or the sender may have cancelled. All three checks —
 * state, generation, and no existing artifact — are compare-and-swap guards, and losing one
 * is a correct outcome rather than an error (docs/ARCHITECTURE.md invariant 6). That is why
 * {@see PublicationSuperseded} is handled separately from a real failure: a superseded
 * attempt must not push a completed or cancelled envelope into `finalization_failed`.
 *
 * **Nothing is published until the bytes have been read back.** `ArtifactStore::putVerified()`
 * re-reads through the storage adapter and re-hashes; only then does step 3 run, and only
 * step 3 calls `markCompleted()`. That ordering is docs/ARCHITECTURE.md invariant 5 —
 * "a completed envelope has a durable, validated final PDF" — expressed as control flow.
 *
 * ## Recovery
 *
 * A worker that dies between the upload and the publication leaves a run in `uploaded` with
 * its outputs recorded. The retry (`retryFinalization()` then re-dispatch) finds it, confirms
 * the bytes are still there and still hash to what was recorded, and publishes *those* bytes.
 * It does not re-render: re-sealing would burn a second timestamp, produce a second set of
 * objects, and give the agreement a different digest from the one the crashed attempt had
 * already proved durable.
 */
final readonly class EnvelopeFinalizer
{
    public function __construct(
        private EnvelopeStateMachine $stateMachine,
        private PdfSealer $sealer,
        private ArtifactValidator $validator,
        private SealIdentity $sealIdentity,
        private ExecutedDocumentRenderer $renderer,
        private CompletionReportDocument $completionReport,
        private ArtifactStore $store,
        private DocumentBlobStore $documents,
        private TextRedactor $redactor,
        private string $disk,
    ) {}

    /**
     * Run one finalization attempt to completion, or fail closed.
     *
     * @throws FinalizationException
     */
    public function finalize(Envelope $envelope): FinalizationRun
    {
        [$run, $input] = $this->begin($envelope);

        try {
            $prepared = $this->prepare($run, $input);

            return $this->publish($run, $prepared);
        } catch (PublicationSuperseded $superseded) {
            // A race resolved against this attempt. The envelope is in the state somebody
            // else legitimately put it in, so it is left exactly as it is.
            $this->recordFailure($run, $superseded);

            return $run->refresh();
        } catch (Throwable $failure) {
            $this->recordFailure($run, $failure);

            if ($failure instanceof DocumentReadUnavailable && $failure->isTransient()) {
                // The document could not be read on the service side: the read's child process
                // failed. Nothing about the envelope or its document is wrong, so it is not put in
                // `finalization_failed`, which an operator retries by hand. It stays `finalizing`
                // with this attempt recorded as failed, and `esign:finalization:resume` re-dispatches
                // it once the attempt has been quiet for the resume window — the recovery a crashed
                // worker gets. Isolation that is unavailable is not transient, and fails visibly below.
                throw new FinalizationException(
                    'Finalization could not read the document on the service side and will be retried: '
                    .$this->redact($failure->getMessage()),
                    previous: $failure,
                );
            }

            $this->markFailed($run, $failure);

            throw $failure instanceof FinalizationException
                ? $failure
                : new FinalizationException(
                    'Finalization failed: '.$this->redact($failure->getMessage()),
                    previous: $failure,
                );
        }
    }

    // -------------------------------------------------------------------------------------
    // Step 1 — under the envelope lock
    // -------------------------------------------------------------------------------------

    /**
     * @return array{FinalizationRun, FinalizationInput}
     */
    private function begin(Envelope $envelope): array
    {
        return DB::transaction(function () use ($envelope): array {
            $locked = Envelope::query()->whereKey($envelope->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(Envelope::class, [$envelope->getKey()]);
            }

            if ($locked->state !== EnvelopeState::Finalizing) {
                // Deliberately before any run row is written: an envelope that is not
                // finalizing has not asked for this, and recording an attempt against it
                // would invent history.
                throw new FinalizationException(
                    'Finalization was requested for an envelope in state "'.$locked->state->value.'". '
                    .'Only a finalizing envelope can be finalized; nothing was attempted.',
                );
            }

            $generation = 1 + (int) FinalizationRun::query()
                ->where('envelope_id', $locked->getKey())
                ->max('generation');

            $input = FinalizationInput::capture($locked);

            $run = FinalizationRun::query()->create([
                'envelope_id' => $locked->getKey(),
                'generation' => $generation,
                'state' => FinalizationRunState::Started->value,
                'input_snapshot' => $input->toArray(),
                'started_at' => CarbonImmutable::now(),
            ]);

            return [$run, $input];
        });
    }

    // -------------------------------------------------------------------------------------
    // Step 2 — outside the lock
    // -------------------------------------------------------------------------------------

    /**
     * @return list<PreparedArtifact>
     */
    private function prepare(FinalizationRun $run, FinalizationInput $input): array
    {
        $reused = $this->reusableArtifacts($run, $input);

        if ($reused !== []) {
            $run->update([
                'state' => FinalizationRunState::Uploaded->value,
                'outputs' => array_map(static fn (PreparedArtifact $a): array => $a->toArray(), $reused),
            ]);

            return $reused;
        }

        $prepared = $this->render($input, $run->generation);

        $run->update(['state' => FinalizationRunState::Rendered->value]);

        foreach ($prepared as $artifact) {
            $this->store->putVerified($artifact->disk, $artifact->key, $artifact->bytes, $artifact->sha256);
        }

        $run->update([
            'state' => FinalizationRunState::Uploaded->value,
            'outputs' => array_map(static fn (PreparedArtifact $a): array => $a->toArray(), $prepared),
        ]);

        return $prepared;
    }

    /**
     * Bytes an earlier attempt already proved durable, or `[]`.
     *
     * Two things have to hold, and both are checked rather than assumed: the earlier run was
     * rendering the same immutable inputs (equal snapshot digests), and every object it
     * uploaded is still present and still hashes to what was recorded. A stored object that
     * has drifted is not reused — the attempt renders again instead, which is slower and
     * correct.
     *
     * @return list<PreparedArtifact>
     */
    private function reusableArtifacts(FinalizationRun $run, FinalizationInput $input): array
    {
        $candidates = FinalizationRun::query()
            ->where('envelope_id', $run->envelope_id)
            ->where('id', '!=', $run->getKey())
            ->whereNotNull('outputs')
            ->orderByDesc('generation')
            ->get();

        foreach ($candidates as $candidate) {
            if (! $candidate->canSupplyBytesFor($input)) {
                continue;
            }

            try {
                $prepared = array_values(array_map(
                    static fn (array $output): PreparedArtifact => PreparedArtifact::fromRunOutput(
                        $output,
                        $input->workspacePublicId,
                        $input->envelopePublicId,
                    ),
                    $candidate->outputs ?? [],
                ));

                // The three envelope-level artifacts, and one more per document of a set.
                if (count($prepared) !== 3 + count($input->documents)) {
                    continue;
                }

                foreach ($prepared as $artifact) {
                    $digest = $this->store->digestOf($artifact->disk, $artifact->key->value);

                    if (! hash_equals($artifact->sha256, $digest)) {
                        continue 2;
                    }
                }

                return $prepared;
            } catch (Throwable) {
                // An unusable record of an earlier attempt is not a reason to fail this one.
                continue;
            }
        }

        return [];
    }

    /**
     * Render, seal, validate, and hash. Nothing here touches the database or the object store.
     *
     * @return list<PreparedArtifact>
     */
    private function render(FinalizationInput $input, int $generation): array
    {
        $reviewPdfs = $this->reviewSet($input);

        $report = CompletionReport::build(
            $input,
            $this->sealIdentity->keyId(),
            $this->sealIdentity->certificateFingerprint(),
        );

        $reportPdf = $this->completionReport->render($report);

        // What the seal will commit to: the evidence that exists before there is a seal
        // (EvidenceSealBinding). Every sealed PDF below carries it inside its signed byte range.
        $binding = EvidenceDocument::sealBinding($input, $generation, hash('sha256', $reportPdf), strlen($reportPdf));

        $schema = $this->schemaFor($input);
        $documentPdfs = [];

        if ($input->hasDocumentSet()) {
            $rendered = $this->renderer->renderSet($input, $this->setOf($input), $reviewPdfs, $reportPdf, $schema);
            $executed = $rendered['combined'];
            $documentPdfs = $rendered['documents'];
        } else {
            $executed = $this->renderer->render($input, $reviewPdfs[1], $reportPdf, $schema);
        }

        [$sealed, $validation] = $this->sealAndVerify($executed, $input, 'Executed agreement sealed by the service', $binding);

        $sealedAt = CarbonImmutable::now()->utc()->toIso8601ZuluString();

        $validationArray = EvidenceDocument::validationReport($validation);

        // Each document of a set on its own (issue #163). Sealed and read back exactly as the
        // whole agreement is: a set of N publishes N + 1 sealed PDFs, or none.
        $documentArtifacts = [];
        $documentValidations = [];

        foreach ($documentPdfs as $position => $pdf) {
            [$documentSealed, $documentValidation] = $this->sealAndVerify(
                $pdf,
                $input,
                'Document '.$position.' of the executed agreement, sealed by the service',
                $binding,
            );

            $documentValidations[$position] = $documentValidation;
            $documentArtifacts[$position] = PreparedArtifact::of(
                kind: ArtifactKind::ExecutedDocument,
                bytes: $documentSealed->pdf,
                disk: $this->disk,
                workspacePublicId: $input->workspacePublicId,
                envelopePublicId: $input->envelopePublicId,
                sealKeyId: $documentSealed->keyId,
                sealCertificateSha256: $this->sealIdentity->certificateFingerprint(),
                assuranceLevelReached: $documentSealed->level,
                validationReport: EvidenceDocument::validationReport($documentValidation),
                slot: (int) $position,
            );
        }

        $executedArtifact = PreparedArtifact::of(
            kind: ArtifactKind::ExecutedPdf,
            bytes: $sealed->pdf,
            disk: $this->disk,
            workspacePublicId: $input->workspacePublicId,
            envelopePublicId: $input->envelopePublicId,
            sealKeyId: $sealed->keyId,
            sealCertificateSha256: $this->sealIdentity->certificateFingerprint(),
            assuranceLevelReached: $sealed->level,
            validationReport: $validationArray,
        );

        $reportArtifact = PreparedArtifact::of(
            kind: ArtifactKind::CompletionReport,
            bytes: $reportPdf,
            disk: $this->disk,
            workspacePublicId: $input->workspacePublicId,
            envelopePublicId: $input->envelopePublicId,
            sealKeyId: $sealed->keyId,
            sealCertificateSha256: $this->sealIdentity->certificateFingerprint(),
        );

        // Built last, because it is the document that names the other two by digest — and
        // its own digest is deliberately not in it.
        $evidenceJson = EvidenceDocument::build(
            input: $input,
            generation: $generation,
            sealKeyId: $sealed->keyId,
            sealCertificateSha256: $this->sealIdentity->certificateFingerprint(),
            sealSubject: $this->sealIdentity->subject(),
            sealDigestAlgorithm: $sealed->digestAlgorithm,
            timestampAuthority: $sealed->timestampAuthority,
            requested: $input->assuranceLevel,
            reached: $sealed->level,
            validation: $validation,
            sealedAt: $sealedAt,
            artifactDigests: [
                ArtifactKind::ExecutedPdf->value => $executedArtifact->sha256,
                ArtifactKind::CompletionReport->value => $reportArtifact->sha256,
                ...array_combine(
                    array_map(static fn (int $position): string => ArtifactKind::ExecutedDocument->value.':'.$position, array_keys($documentArtifacts)),
                    array_map(static fn (PreparedArtifact $artifact): string => $artifact->sha256, array_values($documentArtifacts)),
                ),
            ],
            artifactSizes: [
                ArtifactKind::ExecutedPdf->value => $executedArtifact->byteCount,
                ArtifactKind::CompletionReport->value => $reportArtifact->byteCount,
                ...array_combine(
                    array_map(static fn (int $position): string => ArtifactKind::ExecutedDocument->value.':'.$position, array_keys($documentArtifacts)),
                    array_map(static fn (PreparedArtifact $artifact): int => $artifact->byteCount, array_values($documentArtifacts)),
                ),
            ],
            documentValidations: array_map(
                static fn (ValidationReport $report): ?string => $report->reachedLevel()?->value,
                $documentValidations,
            ),
            sealBinding: $binding,
        );

        // The digest was computed before the seal, from the evidence as it was going to be. Hold
        // the evidence actually written to it, so a published pair can never disagree.
        if (! hash_equals($binding->digest, EvidenceSealBinding::digestOf($evidenceJson))) {
            throw new FinalizationException(
                'The evidence document does not reproduce the evidence digest sealed into the executed PDF. '
                .'Nothing is published.',
            );
        }

        $evidenceArtifact = PreparedArtifact::of(
            kind: ArtifactKind::EvidenceJson,
            bytes: $evidenceJson,
            disk: $this->disk,
            workspacePublicId: $input->workspacePublicId,
            envelopePublicId: $input->envelopePublicId,
            sealKeyId: $sealed->keyId,
            sealCertificateSha256: $this->sealIdentity->certificateFingerprint(),
        );

        return [$executedArtifact, $reportArtifact, $evidenceArtifact, ...array_values($documentArtifacts)];
    }

    /**
     * Seal, then read the bytes back independently of the sealer's own check: "the backend was
     * asked for profile X" is not evidence that the bytes reach profile X. Fails closed on any
     * sealing exception, because the level requested is the level the bytes must reach and a
     * sealer that cannot reach it throws rather than downgrading.
     *
     * The evidence binding is read back the same way: it must be the one requested, exactly once,
     * inside the byte range the CMS was just verified over.
     *
     * @return array{0: SealedArtifact, 1: ValidationReport}
     */
    private function sealAndVerify(string $pdf, FinalizationInput $input, string $reason, EvidenceBinding $binding): array
    {
        $sealed = $this->sealer->seal(new SealRequest(
            pdf: $pdf,
            level: $input->assuranceLevel,
            reason: $reason,
            location: 'BWH eSign',
            evidenceBinding: $binding,
        ));

        $validation = $this->validator->validate($sealed->pdf);

        if (! $validation->isValid() || $validation->reachedLevel() !== $input->assuranceLevel) {
            throw new FinalizationException(
                'The sealed document did not validate at PAdES '.$input->assuranceLevel->value
                .' when it was read back (reported '.($validation->reachedLevel()?->value ?? 'unsigned')
                .'). Nothing is published.',
            );
        }

        try {
            $carried = EvidenceBinding::readSigned($sealed->pdf, $validation);
        } catch (SealFailedException $unreadable) {
            throw new FinalizationException($unreadable->getMessage().' Nothing is published.', previous: $unreadable);
        }

        if ($carried === null || ! $carried->equals($binding)) {
            throw new FinalizationException(
                'The sealed document does not carry the evidence binding inside its signed byte range. '
                .'Nothing is published.',
            );
        }

        return [$sealed, $validation];
    }

    /**
     * Every member's review bytes, by position, each checked against the digest the set froze,
     * and the set against the digest every acceptance binds.
     *
     * @return array<int, string>
     */
    private function reviewSet(FinalizationInput $input): array
    {
        if (! $input->hasDocumentSet()) {
            return [1 => $this->reviewBytes($input)];
        }

        $set = $this->setOf($input);

        if (! hash_equals($input->documentSha256, $set->digest())) {
            throw new FinalizationException(
                'The document set no longer hashes to the digest the envelope and every attestation are '
                .'bound to. Nothing is published.',
            );
        }

        $bytes = [];

        foreach ($set->entries as $entry) {
            $revision = DocumentRevision::query()->findOrFail($entry->revisionId);
            $read = $this->documents->disk($revision->disk)->get($revision->path);

            if (! is_string($read) || $read === '' || ! hash_equals($entry->sha256, hash('sha256', $read))) {
                throw new FinalizationException(
                    'Document '.$entry->position.' of the set could not be read, or no longer hashes to the digest '
                    .'the set froze. Nothing is published.',
                );
            }

            $bytes[$entry->position] = $read;
        }

        return $bytes;
    }

    private function setOf(FinalizationInput $input): DocumentSet
    {
        return DocumentSet::of(array_map(static fn (array $document): array => [
            'revision_id' => $document['revision_id'],
            'title' => $document['title'],
            'sha256' => $document['sha256'],
            'page_count' => $document['page_count'],
        ], $input->documents));
    }

    /**
     * The reviewed revision's bytes, checked against the digest the envelope froze.
     *
     * Checked rather than trusted, because everything downstream — the attestations, the
     * evidence document, the seal — asserts that the executed document was built from
     * exactly these bytes.
     */
    private function reviewBytes(FinalizationInput $input): string
    {
        $revision = DocumentRevision::query()->findOrFail($input->documentRevisionId);

        $bytes = $this->documents->disk($revision->disk)->get($revision->path);

        if (! is_string($bytes) || $bytes === '') {
            throw new FinalizationException(
                'The reviewed document revision could not be read from storage, so there is nothing '
                .'to execute. Nothing is published.',
            );
        }

        if (! hash_equals($input->documentSha256, hash('sha256', $bytes))) {
            throw new FinalizationException(
                'The reviewed document revision no longer hashes to the digest the envelope and every '
                .'attestation are bound to. Nothing is published.',
            );
        }

        return $bytes;
    }

    private function schemaFor(FinalizationInput $input): FieldSchemaDocument
    {
        return Envelope::query()
            ->where('public_id', $input->envelopePublicId)
            ->firstOrFail()
            ->fieldSchema();
    }

    // -------------------------------------------------------------------------------------
    // Step 3 — a new transaction
    // -------------------------------------------------------------------------------------

    /**
     * @param  list<PreparedArtifact>  $prepared
     */
    private function publish(FinalizationRun $run, array $prepared): FinalizationRun
    {
        return DB::transaction(function () use ($run, $prepared): FinalizationRun {
            $locked = Envelope::query()->whereKey($run->envelope_id)->lockForUpdate()->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(Envelope::class, [$run->envelope_id]);
            }

            if ($locked->state !== EnvelopeState::Finalizing) {
                throw new PublicationSuperseded(
                    'The envelope moved to "'.$locked->state->value.'" while this attempt was rendering, '
                    .'so it publishes nothing.',
                );
            }

            $latest = (int) FinalizationRun::query()->where('envelope_id', $run->envelope_id)->max('generation');

            if ($latest !== $run->generation) {
                throw new PublicationSuperseded(
                    'A newer finalization attempt (generation '.$latest.') has started, so generation '
                    .$run->generation.' publishes nothing.',
                );
            }

            if (Artifact::query()->where('envelope_id', $run->envelope_id)->exists()) {
                throw new PublicationSuperseded(
                    'This envelope already has published artifacts, so nothing further is published. '
                    .'Completed evidence is never replaced.',
                );
            }

            $executedRef = '';

            foreach ($prepared as $artifact) {
                $row = Artifact::query()->create([
                    ...$artifact->rowAttributes((int) $run->envelope_id, $run->generation),
                    'published_at' => CarbonImmutable::now(),
                ]);

                if ($artifact->kind === ArtifactKind::ExecutedPdf) {
                    $executedRef = $row->public_id;
                }
            }

            if ($executedRef === '') {
                throw new FinalizationException(
                    'No executed PDF was prepared, so there is nothing for the completion to refer to.',
                );
            }

            // Publishes `signing_request.completed` through the sink inside this transaction,
            // so the state change and its event are one atomic fact.
            $this->stateMachine->markCompleted($locked, $executedRef, $locked->version);

            $run->update([
                'state' => FinalizationRunState::Published->value,
                'error' => null,
                'finished_at' => CarbonImmutable::now(),
            ]);

            return $run;
        });
    }

    // -------------------------------------------------------------------------------------
    // Step 4 — failure
    // -------------------------------------------------------------------------------------

    private function recordFailure(FinalizationRun $run, Throwable $failure): void
    {
        $run->update([
            'state' => FinalizationRunState::Failed->value,
            'error' => $this->redact($failure->getMessage()),
            'finished_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Put the envelope into `finalization_failed`, if this attempt still speaks for it.
     *
     * Two guards, both checked under the envelope lock — the same compare-and-swap
     * {@see publish()} applies, for the same reason:
     *
     *  - **The envelope is still `finalizing`.** By the time a failure is recorded it may have
     *    been completed by another attempt or moved by an operator, and in both cases the state
     *    it is in is the right one. What must never happen is a failure being silently
     *    swallowed into `completed`, and that cannot happen because only {@see publish()} calls
     *    `markCompleted()`.
     *  - **This run is still the newest generation.** A newer attempt that started while this
     *    one worked owns the envelope now; this one could never have published (publication
     *    refuses an obsolete generation), so its failure must not fail the envelope either.
     *    Otherwise an old attempt erroring late would push the envelope out of `finalizing`
     *    and the healthy newer attempt would find nothing to publish into. The obsolete run's
     *    own row already records its error; that is where it belongs.
     */
    private function markFailed(FinalizationRun $run, Throwable $failure): void
    {
        $reason = $this->redact($failure->getMessage());

        try {
            DB::transaction(function () use ($run, $reason): void {
                $locked = Envelope::query()->whereKey($run->envelope_id)->lockForUpdate()->first();

                if ($locked === null || $locked->state !== EnvelopeState::Finalizing) {
                    return;
                }

                $latest = (int) FinalizationRun::query()->where('envelope_id', $run->envelope_id)->max('generation');

                if ($latest !== $run->generation) {
                    return;
                }

                $this->stateMachine->markFinalizationFailed($locked, $reason, $locked->version);
            });
        } catch (SigningException|ModelNotFoundException) {
            // The envelope moved between the read and the transition. Its current state is the
            // legal outcome of whatever else happened; the run row records why this attempt did
            // not publish.
        }
    }

    /**
     * A failure message fit to store: no credentials, no long opaque runs, and bounded.
     *
     * Storage keys carry digests and a sealing error can name a certificate subject or a TSA
     * endpoint, so the same redaction the delivery modules apply to their attempt logs applies
     * here (docs/HANDOFF.md section 8, minimized evidence).
     */
    private function redact(string $message): string
    {
        return $this->redactor->redact($message, [], FinalizationRun::MAX_ERROR_LENGTH);
    }
}

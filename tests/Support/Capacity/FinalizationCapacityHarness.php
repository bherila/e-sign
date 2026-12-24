<?php

declare(strict_types=1);

namespace Tests\Support\Capacity;

use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Contracts\PdfSealer;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Evidence\Finalization\Jobs\FinalizeEnvelope;
use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Evidence\Sealing\SealedArtifact;
use App\Domain\Evidence\Sealing\SealRequest;
use App\Domain\Evidence\Sealing\ValidationReport;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Preparation\Assembly\AssembledDocument;
use App\Domain\Preparation\Contracts\PdfAssembler;
use App\Domain\Preparation\Documents\DocumentIntake;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Isolation\DocumentIsolation;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\FinalizationScenario;
use Tests\Support\SigningFixtures;
use Tests\Support\SigningScenario;
use Throwable;

/**
 * Takes one {@see CapacityWorkload} through admission, signing, finalization and export, and
 * measures the finalization (issue #280, docs/operations/capacity.md).
 *
 * Everything on the measured path is the product: documents enter through
 * {@see DocumentIntake} (the real preflight, under the configured limits), the set through the
 * real envelope factory (the real set ceilings), acceptances through the real state machine,
 * and finalization through the queued {@see FinalizeEnvelope} job with the real assembler,
 * sealer, validator and artifact store. The only additions are pass-through decorators on those
 * four ports, which time each call and fold PHP's peak memory into a {@see StageRecorder}.
 *
 * Generation, intake and signing happen before the measured window; PHP's peak counter is reset
 * when the job starts. A process-level view (resident set of the whole tree, temporary space)
 * is the runner's to take — `scripts/finalization-capacity.php` watches the phase file this
 * harness writes, so it can attribute its samples to `prepare`, `finalize`, `verify` and
 * `export`.
 *
 * Runs only inside a Laravel test (it needs the container and the in-memory database), and
 * keeps every byte it stores under a private working directory it deletes afterwards.
 */
final class FinalizationCapacityHarness
{
    /** Seller fields: moved to the set's last page, so the last member carries overlays too. */
    private const SELLER_FIELDS = ['seller_signature', 'seller_title', 'seller_signed_at', 'seller_notes'];

    private readonly StageRecorder $recorder;

    private readonly string $workDirectory;

    private ?SigningScenario $scenario = null;

    /** @var list<array<string, int|string|null>> */
    private array $manifest = [];

    /** @var list<int> */
    private array $revisionIds = [];

    /**
     * @param  string  $isolation  `in_process`, `process` or `auto` (docs/adr/0006).
     * @param  string|null  $phaseFile  Where the current phase is written for the runner, or null.
     * @param  float  $jobPauseSeconds  Added to every job inside its measured window, so the
     *                                  runner's tests can make jobs take a known time.
     */
    public function __construct(
        private readonly CapacityWorkload $workload,
        private readonly string $isolation = 'in_process',
        private readonly ?string $phaseFile = null,
        ?string $workDirectory = null,
        private readonly float $jobPauseSeconds = 0.0,
    ) {
        $this->recorder = new StageRecorder;
        $this->workDirectory = $workDirectory ?? sys_get_temp_dir().'/esign-capacity-'.bin2hex(random_bytes(6));
    }

    /**
     * Run the workload end to end and return its measurements.
     *
     * Admission refusing the set is a result, not an error: it is what the issue's page probe
     * is for. Anything that goes wrong after admission throws, so a failure cannot be
     * mistaken for a missing measurement.
     *
     * @param  int  $repeat  Envelopes finalized one after another in this process, to see what
     *                       a long-lived worker retains between jobs. The first is the
     *                       fresh-worker measurement.
     * @return array<string, mixed>
     */
    public function run(int $repeat = 1, bool $export = true): array
    {
        $result = [
            'workload' => $this->workload->toArray(),
            'isolation' => $this->isolation,
            'php' => [
                'version' => PHP_VERSION,
                'memory_limit' => (string) ini_get('memory_limit'),
            ],
        ];

        $this->configure();

        try {
            $this->phase('prepare');

            try {
                $envelopes = $this->prepare(max(1, $repeat));
            } catch (AdmissionRefused $refused) {
                return $result + [
                    'admission' => ['accepted' => false, 'reason' => $refused->getMessage()],
                    'documents' => $this->manifest,
                ];
            }

            $result['admission'] = ['accepted' => true];
            $result['documents'] = $this->manifest;
            $result['set'] = [
                'documents' => count($this->manifest),
                'bytes' => array_sum(array_column($this->manifest, 'bytes')),
                'pages' => array_sum(array_column($this->manifest, 'pages')),
            ];

            $this->instrument();
            $runs = [];

            foreach ($envelopes as $index => $envelope) {
                gc_collect_cycles();
                $this->phase('finalize', $index + 1);
                $baseline = memory_get_usage(true);
                $started = hrtime(true);

                $failure = null;

                $pause = $this->jobPauseSeconds;

                $this->recorder->measure('finalize', static function () use ($envelope, &$failure, $pause): void {
                    if ($pause > 0) {
                        usleep((int) ($pause * 1_000_000));
                    }

                    try {
                        Bus::dispatchSync(new FinalizeEnvelope($envelope->public_id));
                    } catch (Throwable $thrown) {
                        // The job has already recorded the failure on the run and the envelope;
                        // what it left behind is part of the measurement.
                        $failure = $thrown;
                    }
                });

                $runs[] = [
                    'envelope' => $index + 1,
                    'seconds' => round((hrtime(true) - $started) / 1e9, 3),
                    'baseline_allocated' => $baseline,
                    'retained_allocated' => memory_get_usage(true),
                ];

                if ($index === 0) {
                    // The fresh-worker measurement is the first job's alone.
                    $result['finalize'] = $runs[0] + ['stages' => $this->recorder->stages()];
                }

                if ($failure !== null) {
                    $this->recorder->disable();
                    $this->phase('failed');

                    return $result + [
                        'repeat' => $runs,
                        'failure' => [
                            'envelope' => $index + 1,
                            'error' => $failure::class.': '.mb_substr($failure->getMessage(), 0, 500),
                            'envelope_state' => $envelope->refresh()->state->value,
                        ],
                    ];
                }
            }

            $result['repeat'] = $runs;

            if ($export) {
                $this->phase('export');
                $result['export'] = $this->export($envelopes[0]);
            }

            $this->recorder->disable();
            $this->phase('verify');
            $result['verification'] = $this->verify($envelopes);
            $this->phase('done');

            return $result;
        } finally {
            File::deleteDirectory($this->workDirectory);
        }
    }

    /** Point the documents disk, the export staging directory and document isolation at this run. */
    private function configure(): void
    {
        File::ensureDirectoryExists($this->workDirectory.'/documents', 0700);
        File::ensureDirectoryExists($this->workDirectory.'/export', 0700);

        config([
            'filesystems.disks.documents' => [
                'driver' => 'local',
                'root' => $this->workDirectory.'/documents',
                'visibility' => 'private',
                'serve' => false,
                'throw' => true,
                'report' => false,
            ],
            'esign.documents.disk' => 'documents',
            'esign.finalization.export_working_directory' => $this->workDirectory.'/export',
            'esign.documents.isolation.mode' => $this->isolation,
        ]);

        Storage::forgetDisk('documents');
        app()->forgetInstance(DocumentIsolation::class);
        FinalizationScenario::configureSeal();
    }

    /**
     * Generate, admit and sign. Each document is generated, taken through intake and released
     * before the next is generated, so preparation never holds the whole set.
     *
     * @return list<Envelope>
     *
     * @throws AdmissionRefused
     */
    private function prepare(int $envelopes): array
    {
        $this->scenario = SigningScenario::create()->bind();
        $intake = app(DocumentIntake::class);
        $members = [];

        for ($position = 1; $position <= $this->workload->count(); $position++) {
            $spec = $this->workload->documents[$position - 1];
            $bytes = $this->workload->bytes($position);
            $title = 'Synthetic capacity document '.$position;
            $entry = [
                'position' => $position,
                'source' => $spec['fixture'] ?? $spec['variant'] ?? null,
                'seed' => $spec['seed'] ?? null,
                'generated_bytes' => strlen($bytes),
                'generated_sha256' => hash('sha256', $bytes),
            ];

            $document = $intake->intakeBytes(
                $this->scenario->workspace,
                $bytes,
                $title,
                AuditActor::system('capacity-harness'),
                uploader: $this->scenario->user,
            );
            unset($bytes);

            $revision = $document->reviewRevision();

            if (! $document->isReady() || $revision === null) {
                $this->manifest[] = $entry + ['admitted' => false];

                throw new AdmissionRefused(sprintf(
                    'Intake refused document %d: %s',
                    $position,
                    json_encode($document->rejectionFindings(), JSON_UNESCAPED_SLASHES) ?: 'no findings recorded',
                ));
            }

            $this->manifest[] = $entry + [
                'admitted' => true,
                'pages' => (int) $revision->page_count,
                'bytes' => (int) $revision->bytes,
                'sha256' => $revision->sha256,
            ];
            $this->revisionIds[] = (int) $revision->getKey();
            $members[] = [
                'revision_id' => (int) $revision->getKey(),
                'title' => $title,
                'sha256' => $revision->sha256,
                'page_count' => (int) $revision->page_count,
            ];
        }

        $set = DocumentSet::of($members);
        $lastPage = $set->totalPages();
        $schema = SigningFixtures::sequentialTwoSigners();

        foreach (self::SELLER_FIELDS as $field) {
            $schema = SigningFixtures::mutateField($schema, $field, ['page' => $lastPage]);
        }

        $snapshot = [
            'title' => 'Synthetic capacity envelope ('.$this->workload->name.')',
            'document_revision_id' => $members[0]['revision_id'],
            'document_sha256' => $set->digest(),
            'field_schema' => $schema,
            'assurance_level' => AssuranceLevel::PadesBB->value,
        ];

        if (count($members) > 1) {
            $snapshot['additional_document_revision_ids'] = array_slice(array_column($members, 'revision_id'), 1);
        }

        $prepared = [];

        for ($index = 0; $index < $envelopes; $index++) {
            try {
                $envelope = $this->scenario->sent($snapshot);
            } catch (Throwable $refused) {
                throw new AdmissionRefused('The envelope was refused: '.$refused->getMessage(), previous: $refused);
            }

            $this->scenario->signAs($envelope, $this->scenario->recipient($envelope, 'buyer'), 'session-buyer');
            $this->scenario->signAs($envelope->refresh(), $this->scenario->recipient($envelope, 'seller'), 'session-seller');

            $envelope->refresh();

            if ($envelope->state !== EnvelopeState::Finalizing) {
                throw new RuntimeException('The capacity envelope did not reach finalizing; it is '.$envelope->state->value.'.');
            }

            $prepared[] = $envelope;
        }

        return $prepared;
    }

    /** Wrap the four ports finalization does its heavy work through. Pass-through otherwise. */
    private function instrument(): void
    {
        $recorder = $this->recorder;

        app()->extend(PdfAssembler::class, static fn (PdfAssembler $inner): PdfAssembler => new class($inner, $recorder) implements PdfAssembler
        {
            public function __construct(private readonly PdfAssembler $inner, private readonly StageRecorder $recorder) {}

            public function assemble(string $pdfBytes, array $overlays = [], array $appendedDocuments = []): AssembledDocument
            {
                return $this->recorder->measure('assemble', fn (): AssembledDocument => $this->inner->assemble($pdfBytes, $overlays, $appendedDocuments));
            }
        });

        app()->extend(PdfSealer::class, static fn (PdfSealer $inner): PdfSealer => new class($inner, $recorder) implements PdfSealer
        {
            public function __construct(private readonly PdfSealer $inner, private readonly StageRecorder $recorder) {}

            public function seal(SealRequest $request): SealedArtifact
            {
                return $this->recorder->measure('seal', fn (): SealedArtifact => $this->inner->seal($request));
            }

            public function preflight(AssuranceLevel $level): void
            {
                $this->inner->preflight($level);
            }
        });

        app()->extend(ArtifactValidator::class, static fn (ArtifactValidator $inner): ArtifactValidator => new class($inner, $recorder) implements ArtifactValidator
        {
            public function __construct(private readonly ArtifactValidator $inner, private readonly StageRecorder $recorder) {}

            public function validate(string $pdf): ValidationReport
            {
                return $this->recorder->measure('validate', fn (): ValidationReport => $this->inner->validate($pdf));
            }
        });

        app()->extend(ArtifactStore::class, static fn (ArtifactStore $inner): ArtifactStore => new class($inner, $recorder) implements ArtifactStore
        {
            public function __construct(private readonly ArtifactStore $inner, private readonly StageRecorder $recorder) {}

            public function putVerified(string $disk, ArtifactStorageKey $key, string $bytes, string $sha256): void
            {
                $this->recorder->measure('store', fn () => $this->inner->putVerified($disk, $key, $bytes, $sha256));
            }

            public function move(string $disk, string $from, string $to): void
            {
                $this->inner->move($disk, $from, $to);
            }

            public function digestOf(string $disk, string $path): string
            {
                return $this->inner->digestOf($disk, $path);
            }

            public function exists(string $disk, string $path): bool
            {
                return $this->inner->exists($disk, $path);
            }

            public function get(string $disk, string $path): string
            {
                return $this->inner->get($disk, $path);
            }

            public function readStream(string $disk, string $path)
            {
                return $this->inner->readStream($disk, $path);
            }

            public function listWithTimestamps(string $disk, string $prefix): array
            {
                return $this->inner->listWithTimestamps($disk, $prefix);
            }

            public function delete(string $disk, string $path): void
            {
                $this->inner->delete($disk, $path);
            }
        });
    }

    /** @return array<string, mixed> */
    private function export(Envelope $envelope): array
    {
        $started = hrtime(true);
        $path = $this->recorder->measure('export', static fn (): string => app(EvidenceExporter::class)->bundle($envelope->refresh()));

        try {
            return [
                'seconds' => round((hrtime(true) - $started) / 1e9, 3),
                'bytes' => (int) filesize($path),
                'peak_allocated' => $this->recorder->stages()['export']['peak_allocated'],
            ];
        } finally {
            @unlink($path);
        }
    }

    /**
     * The correctness half of the measurement: every published object is there, reads back to
     * its recorded digest and (for a sealed PDF) validates; the inputs are untouched; and each
     * envelope published exactly one completion. Runs after the measured window.
     *
     * @param  list<Envelope>  $envelopes
     * @return array<string, mixed>
     */
    private function verify(array $envelopes): array
    {
        $validator = app(ArtifactValidator::class);
        $disk = Storage::disk('documents');
        $expected = 3 + ($this->workload->count() > 1 ? $this->workload->count() : 0);
        $artifacts = [];

        foreach ($envelopes as $index => $envelope) {
            $envelope->refresh();

            if ($envelope->state !== EnvelopeState::Completed) {
                throw new RuntimeException('Envelope '.($index + 1).' is '.$envelope->state->value.', not completed.');
            }

            $rows = Artifact::query()->where('envelope_id', $envelope->getKey())->orderBy('kind')->orderBy('slot')->get();

            if ($rows->count() !== $expected) {
                throw new RuntimeException('Envelope '.($index + 1).' published '.$rows->count().' artifacts, not '.$expected.'.');
            }

            foreach ($rows as $row) {
                $bytes = (string) $disk->get($row->path);

                if (! hash_equals($row->sha256, hash('sha256', $bytes))) {
                    throw new RuntimeException('Artifact '.$row->kind->value.':'.$row->slot.' does not read back to its digest.');
                }

                $valid = null;

                if ($row->kind->isSealed()) {
                    $valid = $validator->validate($bytes)->isValid();

                    if (! $valid) {
                        throw new RuntimeException('Artifact '.$row->kind->value.':'.$row->slot.' does not validate when read back.');
                    }
                }

                if ($index === 0) {
                    $artifacts[] = ['kind' => $row->kind->value, 'slot' => $row->slot, 'bytes' => strlen($bytes), 'sha256' => $row->sha256, 'validated' => $valid];
                }

                unset($bytes);
            }
        }

        foreach ($this->revisionIds as $position => $id) {
            $revision = DocumentRevision::query()->findOrFail($id);

            if (! hash_equals($revision->sha256, hash('sha256', (string) $disk->get($revision->path)))) {
                throw new RuntimeException('Document '.($position + 1).' changed during finalization.');
            }
        }

        $completions = count(array_filter(
            $this->scenario?->sink->names() ?? [],
            static fn (string $name): bool => $name === EnvelopeEvent::Completed->value,
        ));

        if ($completions !== count($envelopes)) {
            throw new RuntimeException($completions.' completion events for '.count($envelopes).' envelopes.');
        }

        return [
            'envelope_state' => EnvelopeState::Completed->value,
            'artifacts' => $artifacts,
            'artifact_bytes' => array_sum(array_column($artifacts, 'bytes')),
            'completion_events' => $completions,
            'inputs_unchanged' => true,
        ];
    }

    /**
     * Tell the runner where the run is: the phase, the working directory, and which envelope's
     * job is running, so the runner gives each job of a repeated run its own deadline.
     *
     * The runner reads the file at any moment, so it is replaced in one step: written in place, it
     * would be empty for an instant.
     */
    private function phase(string $phase, ?int $job = null): void
    {
        if ($this->phaseFile !== null) {
            file_put_contents($this->phaseFile.'.next', $phase."\n".$this->workDirectory."\n".($job ?? '')."\n");
            rename($this->phaseFile.'.next', $this->phaseFile);
        }
    }
}

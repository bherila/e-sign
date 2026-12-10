<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence\Retention;

use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\BackupManifest;
use App\Domain\Evidence\Retention\Inventory\PublishedArtifactRule;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectClass;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectClassResult;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectInventory;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectVerifier;
use App\Domain\Evidence\Retention\Inventory\RetentionExemption;
use App\Domain\Evidence\Retention\LegalHold;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FinalizationScenario;
use Tests\Support\ImportScenario;
use Tests\Support\RetentionScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * The restore drill's typed inventory of retained objects: every class of stored object this
 * application keeps must come back from a restore intact, and only material removed on purpose
 * may be absent.
 *
 * Each test builds a restored instance holding at least one object of every class, removes or
 * corrupts one, and requires `esign:restore:verify` to fail and name the class. All data is
 * synthetic (AGENTS.md).
 */
class RetainedObjectInventoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Columns that look like a storage reference and are deliberately not one. Empty today; an
     * entry needs a reason, the way `BlobReferences::ignoring()` does in docs/BLOB_STORAGE.md.
     *
     * @var array<string, string>
     */
    private const IGNORED_COLUMNS = [];

    private FinalizationScenario $finalized;

    /** @var array<string, array{disk: string, path: string}> One object per class, owned by that class. */
    private array $targets = [];

    // ---------------------------------------------------------------------------------
    // The inventory covers the schema
    // ---------------------------------------------------------------------------------

    public function test_every_storage_shaped_column_in_the_schema_is_mapped_or_explicitly_ignored(): void
    {
        $mapped = [];
        foreach (RetainedObjectInventory::STORAGE_COLUMNS as $table => $entry) {
            foreach ($entry['columns'] as $column) {
                $mapped[] = $table.'.'.$column;
            }
        }

        $unmapped = [];
        $revisionReferences = [];

        // Only this connection's schema: on MySQL and MariaDB the default lists the tables of
        // every database the user can see, parallel test databases included.
        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            foreach (Schema::getColumns($table['name']) as $column) {
                $name = $table['name'].'.'.$column['name'];

                if ($column['name'] === 'document_revision_id') {
                    $revisionReferences[] = $table['name'];
                }

                if (preg_match('/(^|_)(disk|path|storage_key|object_key)$/', $column['name']) !== 1) {
                    continue;
                }

                if (! in_array($name, $mapped, true) && ! array_key_exists($name, self::IGNORED_COLUMNS)) {
                    $unmapped[] = $name;
                }
            }
        }

        $this->assertSame([], $unmapped, 'A column names a stored object that no retained-object class reads.');

        sort($revisionReferences);
        $declared = array_keys(RetainedObjectInventory::REVISION_REFERENCES);
        sort($declared);
        $this->assertSame($declared, $revisionReferences, 'A table references document revisions without a retained-object class.');
    }

    // ---------------------------------------------------------------------------------
    // A complete restore
    // ---------------------------------------------------------------------------------

    public function test_a_complete_restore_reads_back_every_class(): void
    {
        $this->buildRestoredInstance();

        $results = $this->verifyObjects();

        foreach (RetainedObjectClass::blobClasses() as $class) {
            $result = $results[$class->value];
            $this->assertGreaterThan(0, $result->checked, $class->value.' checked nothing; the test instance is missing that class.');
            $this->assertTrue($result->passed(), $class->value.' failed on a complete restore: '.json_encode($result->findings));
        }

        [$exit, $output] = $this->drill();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Retained objects, by class', $output);
        $this->assertStringContainsString('Restore verified', $output);
    }

    // ---------------------------------------------------------------------------------
    // One object removed, or corrupted, per class
    // ---------------------------------------------------------------------------------

    /**
     * @return array<string, array{RetainedObjectClass}>
     */
    public static function classes(): array
    {
        $cases = [];
        foreach (RetainedObjectClass::cases() as $class) {
            $cases[$class->value] = [$class];
        }

        return $cases;
    }

    #[DataProvider('classes')]
    public function test_a_missing_object_fails_its_class(RetainedObjectClass $class): void
    {
        $this->buildRestoredInstance();
        $target = $this->targets[$class->value];

        Storage::disk($target['disk'])->delete($target['path']);

        if (! $class->readByArtifactVerifier()) {
            $result = $this->verifyObjects()[$class->value];
            $this->assertFalse($result->passed());
            $this->assertGreaterThan(0, $result->missing);
            $this->assertSame(RetainedObjectClassResult::MISSING, $result->findings[0]['problem']);
        }

        [$exit, $output] = $this->drill();

        $this->assertSame(1, $exit, $output);
        $this->assertMatchesRegularExpression(
            '/did not restore intact: [^\n]*\b'.preg_quote($class->value, '/').'\b/',
            $output,
        );
        $this->assertStringContainsString('not verified', $output);
    }

    #[DataProvider('classes')]
    public function test_a_corrupted_object_fails_its_class(RetainedObjectClass $class): void
    {
        $this->buildRestoredInstance();
        $target = $this->targets[$class->value];

        // Same key, different bytes: the object is present and readable, and only the digest the
        // row recorded can tell it is not the object that was backed up.
        Storage::disk($target['disk'])->put($target['path'], '%PDF-1.7 synthetic substitute');

        if (! $class->readByArtifactVerifier()) {
            $result = $this->verifyObjects()[$class->value];
            $this->assertFalse($result->passed());
            $this->assertGreaterThan(0, $result->digestMismatches);
            $this->assertSame(RetainedObjectClassResult::DIGEST_MISMATCH, $result->findings[0]['problem']);
        }

        [$exit, $output] = $this->drill();

        $this->assertSame(1, $exit, $output);
        $this->assertMatchesRegularExpression(
            '/did not restore intact: [^\n]*\b'.preg_quote($class->value, '/').'\b/',
            $output,
        );
    }

    public function test_a_reference_to_an_unconfigured_disk_is_unreadable_not_a_crash(): void
    {
        $this->buildRestoredInstance();

        $document = DB::table('documents')->orderBy('id')->first();
        DB::table('documents')->where('id', $document->id)->update(['original_disk' => 'no-such-disk']);

        $result = $this->verifyObjects()[RetainedObjectClass::OriginalUpload->value];

        $this->assertSame(1, $result->unreadable);
        $this->assertFalse($result->passed());
    }

    public function test_a_document_set_envelope_is_checked_member_by_member(): void
    {
        Storage::fake('documents');

        // Created the ordinary way: `envelopes.document_sha256` is the set's digest, which no
        // single object hashes to.
        $scenario = SigningScenario::create()->bind();
        $first = $scenario->addDocument("%PDF-1.7\n% synthetic master agreement\n%%EOF\n", 1, 'Synthetic master agreement');
        $second = $scenario->addDocument("%PDF-1.7\n% synthetic schedule\n%%EOF\n", 1, 'Synthetic schedule A');
        $set = DocumentSet::of([
            ['revision_id' => (int) $first->getKey(), 'title' => 'Synthetic master agreement', 'sha256' => $first->sha256, 'page_count' => 1],
            ['revision_id' => (int) $second->getKey(), 'title' => 'Synthetic schedule A', 'sha256' => $second->sha256, 'page_count' => 1],
        ]);
        $envelope = $scenario->sent([
            'document_revision_id' => $first->getKey(),
            'document_sha256' => $set->digest(),
            'additional_document_revision_ids' => [$second->getKey()],
        ]);
        $this->assertSame($set->digest(), $envelope->refresh()->document_sha256);
        $this->assertSame(2, DB::table('envelope_documents')->where('envelope_id', $envelope->getKey())->count());

        $intact = $this->verifyObjects([RetainedObjectClass::EnvelopeDocument])[RetainedObjectClass::EnvelopeDocument->value];
        $this->assertTrue($intact->passed(), json_encode($intact->findings));
        // The envelope row's own reference, and each member.
        $this->assertSame(3, $intact->checked);

        // A member that is not the first still has to come back intact.
        Storage::disk('documents')->put($second->path, '%PDF-1.7 synthetic substitute');

        $corrupted = $this->verifyObjects([RetainedObjectClass::EnvelopeDocument])[RetainedObjectClass::EnvelopeDocument->value];
        $this->assertFalse($corrupted->passed());
        $this->assertSame(1, $corrupted->digestMismatches);
    }

    // ---------------------------------------------------------------------------------
    // Material removed on purpose is exempt, and counted
    // ---------------------------------------------------------------------------------

    public function test_purged_envelope_artifacts_are_exempt_and_counted(): void
    {
        $this->buildRestoredInstance();
        $envelope = $this->finalized->envelope;

        RetentionScenario::softDeletedDaysAgo($envelope, 60);
        DB::table('envelopes')->where('id', $envelope->getKey())->update([
            'purge_decided_at' => CarbonImmutable::now()->subDay()->toDateTimeString(),
            'purge_completed_at' => CarbonImmutable::now()->subDay()->toDateTimeString(),
        ]);
        $this->deleteArtifactsOf($envelope);

        $artifacts = $this->verifyObjects([RetainedObjectClass::PublishedArtifact])[RetainedObjectClass::PublishedArtifact->value];
        $this->assertSame(0, $artifacts->checked);
        $this->assertSame(3, $artifacts->exempt[RetentionExemption::PurgeDecided->value] ?? 0);

        // The envelope's source documents are not retention's to remove: they still have to be there.
        $documents = $this->verifyObjects()[RetainedObjectClass::EnvelopeDocument->value];
        $this->assertTrue($documents->passed());

        [$exit, $output] = $this->drill();
        $this->assertSame(0, $exit, $output);
    }

    /**
     * Soft deletion schedules the bytes for the purge; it does not remove them, and inside the
     * grace period it can be undone. Until the purge records its decision the artifacts must have
     * come back, and a drill that lost them is not verified (issue #278).
     */
    public function test_artifacts_of_a_soft_deleted_envelope_without_a_purge_decision_must_restore(): void
    {
        $this->buildRestoredInstance();
        $envelope = $this->finalized->envelope;

        RetentionScenario::softDeletedDaysAgo($envelope, 1);
        $executed = DB::table('artifacts')
            ->where('envelope_id', $envelope->getKey())
            ->where('kind', ArtifactKind::ExecutedPdf->value)
            ->first(['public_id', 'disk', 'path']);
        Storage::disk((string) $executed->disk)->delete((string) $executed->path);

        $artifacts = $this->verifyObjects([RetainedObjectClass::PublishedArtifact])[RetainedObjectClass::PublishedArtifact->value];
        $this->assertSame(3, $artifacts->checked);
        $this->assertSame(1, $artifacts->missing);
        $this->assertSame([], $artifacts->exempt);

        [$exit, $output] = $this->drill();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString(sprintf('artifact %s of envelope %s', $executed->public_id, $envelope->public_id), $output);
        $this->assertStringContainsString('soft-deleted envelope whose purge was never decided', $output);
        $this->assertStringContainsString('did not restore intact: published_artifact', $output);
        $this->assertStringContainsString('not verified', $output);
        $this->assertStringNotContainsString('Restore verified', $output);

        // Nothing about retention is inferred from the missing object.
        $row = DB::table('envelopes')->where('id', $envelope->getKey())->first(['purge_decided_at', 'purge_completed_at']);
        $this->assertNull($row->purge_decided_at);
        $this->assertNull($row->purge_completed_at);
    }

    /**
     * Each recorded state an envelope's artifacts can be in.
     *
     * @return array<string, array{string, int, array<string, int>}> state, artifacts checked, exemptions
     */
    public static function artifactStates(): array
    {
        return [
            'live' => ['live', 3, []],
            'soft-deleted inside the grace period' => ['soft_deleted_in_grace', 3, []],
            'soft-deleted past the grace period, not decided' => ['soft_deleted_past_grace', 3, []],
            'soft-deleted and held' => ['soft_deleted_held', 3, []],
            'purge decided, interrupted' => ['purge_decided', 0, [RetentionExemption::PurgeDecided->value => 3]],
            'purge decided and finished' => ['purge_completed', 0, [RetentionExemption::PurgeDecided->value => 3]],
            'purge decided, deleted_at cleared by hand' => ['purge_decided_restored', 0, [RetentionExemption::PurgeDecided->value => 3]],
            'live, with an unpublished row' => ['unpublished', 3, [RetentionExemption::Unpublished->value => 1]],
        ];
    }

    /**
     * The inventory and the artifact verifier read the same rule ({@see PublishedArtifactRule}),
     * so they must agree on what is checked, what is exempt and why, and what is missing.
     *
     * @param  array<string, int>  $exemptions
     */
    #[DataProvider('artifactStates')]
    public function test_the_inventory_and_the_artifact_verifier_agree_on_which_artifacts_are_retained(string $state, int $checked, array $exemptions): void
    {
        $this->buildRestoredInstance();
        $envelope = $this->finalized->envelope;
        $decided = CarbonImmutable::now()->subDay()->toDateTimeString();

        match ($state) {
            'live' => null,
            'soft_deleted_in_grace' => RetentionScenario::softDeletedDaysAgo($envelope, 1),
            'soft_deleted_past_grace' => RetentionScenario::softDeletedDaysAgo($envelope, 400),
            'soft_deleted_held' => (function () use ($envelope): void {
                RetentionScenario::softDeletedDaysAgo($envelope, 1);
                app(LegalHold::class)->place(Envelope::withTrashed()->findOrFail($envelope->getKey()), 'Synthetic preservation notice', AuditActor::console('test'));
            })(),
            'purge_decided' => DB::table('envelopes')->where('id', $envelope->getKey())
                ->update(['deleted_at' => RetentionScenario::daysAgo(60)->toDateTimeString(), 'purge_decided_at' => $decided]),
            'purge_completed' => DB::table('envelopes')->where('id', $envelope->getKey())
                ->update(['deleted_at' => RetentionScenario::daysAgo(60)->toDateTimeString(), 'purge_decided_at' => $decided, 'purge_completed_at' => $decided]),
            'purge_decided_restored' => DB::table('envelopes')->where('id', $envelope->getKey())
                ->update(['deleted_at' => null, 'purge_decided_at' => $decided]),
            'unpublished' => DB::table('artifacts')->insert([
                'public_id' => (string) Str::ulid(),
                'envelope_id' => $envelope->getKey(),
                'kind' => ArtifactKind::EvidenceJson->value,
                'slot' => 9,
                'disk' => 'documents',
                'path' => 'envelopes/synthetic/unpublished.json',
                'sha256' => hash('sha256', 'synthetic unpublished'),
                'bytes' => 21,
                'generation' => 1,
                'published_at' => null,
                'created_at' => now(),
            ]),
        };

        // The same object lost in every state: whether it is reported is the rule under test.
        $target = $this->targets[RetainedObjectClass::PublishedArtifact->value];
        Storage::disk($target['disk'])->delete($target['path']);

        $inventory = $this->verifyObjects([RetainedObjectClass::PublishedArtifact])[RetainedObjectClass::PublishedArtifact->value];
        // Published artifacts only, as the restore drill runs it: the instance also holds an
        // imported contract document, which the inventory re-reads as a class of its own.
        $run = app(ArtifactIntegrityVerifier::class)->verify(storedDocuments: false);

        $this->assertSame($checked, $inventory->checked);
        $this->assertSame($checked, $run->artifacts_checked);
        $this->assertSame($exemptions, $inventory->exempt);
        $this->assertSame($exemptions, $run->exemptions);
        $this->assertSame($checked > 0 ? 1 : 0, $inventory->missing);
        $this->assertSame($inventory->missing, $run->missing_objects);
    }

    public function test_purged_imported_bytes_and_finished_uploads_are_exempt(): void
    {
        $this->buildRestoredInstance();
        $workspaceId = (int) $this->finalized->signing->workspace->getKey();

        // Retention removed this record's bytes and marked the row; the object is gone on purpose.
        $purged = ImportScenario::record($workspaceId, 'restore-purged');
        DB::table('contract_imported_records')->where('id', $purged->getKey())->update([
            'bytes_purged_at' => CarbonImmutable::now()->toDateTimeString(),
        ]);

        // An upload that became a record, and one that expired unused: neither names bytes that
        // must still exist on their own account.
        $this->insertUpload($workspaceId, 'imported/synthetic/consumed.pdf', consumed: true);
        $this->insertUpload($workspaceId, 'imported/synthetic/expired.pdf', expiresAt: CarbonImmutable::now()->subDay());

        $results = $this->verifyObjects();

        $imported = $results[RetainedObjectClass::ImportedContract->value];
        $this->assertTrue($imported->passed());
        $this->assertSame(1, $imported->exempt[RetentionExemption::ImportedBytesPurged->value] ?? 0);

        $uploads = $results[RetainedObjectClass::ContractImportUpload->value];
        $this->assertTrue($uploads->passed());
        $this->assertSame(1, $uploads->exempt[RetentionExemption::UploadConsumed->value] ?? 0);
        $this->assertSame(1, $uploads->exempt[RetentionExemption::UploadExpired->value] ?? 0);

        [$exit, $output] = $this->drill();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('imported bytes purged by retention', $output);
    }

    public function test_a_soft_deleted_document_is_not_exempt(): void
    {
        $this->buildRestoredInstance();

        // A soft delete is reversible (docs/BLOB_STORAGE.md): the bytes must still be there.
        $document = $this->finalized->signing->document;
        DB::table('documents')->where('id', $document->getKey())->update(['deleted_at' => CarbonImmutable::now()->toDateTimeString()]);
        Storage::disk((string) $document->original_disk)->delete((string) $document->original_path);

        $result = $this->verifyObjects()[RetainedObjectClass::OriginalUpload->value];
        $this->assertSame(1, $result->missing);
    }

    // ---------------------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------------------

    /**
     * One restored instance with at least one object of every class, and a distinct object per
     * class recorded in `$targets` for a test to remove or corrupt.
     */
    private function buildRestoredInstance(): void
    {
        // Completed envelope: three published artifacts, its review revision, its original.
        $this->finalized = RetentionScenario::finalized();
        $signing = $this->finalized->signing;
        $workspace = $signing->workspace;

        $executed = DB::table('artifacts')
            ->where('envelope_id', $this->finalized->envelope->getKey())
            ->where('kind', ArtifactKind::ExecutedPdf->value)
            ->first(['disk', 'path']);
        $this->targets[RetainedObjectClass::PublishedArtifact->value] = ['disk' => (string) $executed->disk, 'path' => (string) $executed->path];

        // A pending envelope with a document of its own, plus a second member of its set.
        $pending = SigningScenario::create(revisionBytes: "%PDF-1.7\n% synthetic pending envelope\n%%EOF\n")->bind();
        $pendingEnvelope = $pending->sent();
        $member = $pending->addDocument("%PDF-1.7\n% synthetic set member\n%%EOF\n", 1);
        DB::table('envelope_documents')->insert([
            'public_id' => (string) Str::ulid(),
            'envelope_id' => $pendingEnvelope->getKey(),
            'position' => 90,
            'document_revision_id' => $member->getKey(),
            'title' => 'Synthetic schedule',
            'sha256' => $member->sha256,
            'page_count' => 1,
            'first_page' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->targets[RetainedObjectClass::EnvelopeDocument->value] = ['disk' => 'documents', 'path' => $pending->revision->path];

        // A document nothing else references: its review revision is only a revision.
        $orphan = RetentionScenario::orphanDocument($workspace, 0);
        $review = DB::table('document_revisions')->where('document_id', $orphan->getKey())->where('kind', 'review')->first();
        $this->targets[RetainedObjectClass::DocumentRevision->value] = ['disk' => 'documents', 'path' => (string) $review->path];

        // The original upload behind the completed envelope.
        $this->targets[RetainedObjectClass::OriginalUpload->value] = [
            'disk' => (string) $signing->document->original_disk,
            'path' => (string) $signing->document->original_path,
        ];

        // A template version and its document set.
        $templateRevision = $signing->addDocument("%PDF-1.7\n% synthetic template document\n%%EOF\n", 1, 'Synthetic template');
        $this->insertTemplateVersion((int) $workspace->getKey(), (int) $templateRevision->getKey(), (string) $templateRevision->sha256);
        $this->targets[RetainedObjectClass::TemplateDocument->value] = ['disk' => 'documents', 'path' => (string) $templateRevision->path];

        // An imported agreement, kept byte for byte.
        $record = ImportScenario::record((int) $workspace->getKey(), 'restore-1');
        Storage::disk('documents')->put($record->path, ImportScenario::pdf('restore-1'));
        $this->targets[RetainedObjectClass::ImportedContract->value] = ['disk' => 'documents', 'path' => $record->path];

        // An upload whose bytes arrived and that is still waiting to be imported.
        $uploadBytes = ImportScenario::pdf('restore-upload');
        $uploadPath = 'contracts/'.$workspace->public_id.'/imported/imported_pdf-'.hash('sha256', $uploadBytes).'.pdf';
        Storage::disk('documents')->put($uploadPath, $uploadBytes);
        $this->insertUpload((int) $workspace->getKey(), $uploadPath, bytes: $uploadBytes);
        $this->targets[RetainedObjectClass::ContractImportUpload->value] = ['disk' => 'documents', 'path' => $uploadPath];

        // A workspace logo.
        $logo = "\x89PNG synthetic logo";
        $logoDigest = hash('sha256', $logo);
        $logoKey = sprintf('branding/%s/%s.png', $workspace->public_id, $logoDigest);
        Storage::disk('documents')->put($logoKey, $logo);
        DB::table('workspace_brandings')->insert([
            'workspace_id' => $workspace->getKey(),
            'logo_storage_key' => $logoKey,
            'logo_sha256' => $logoDigest,
            'logo_mime_type' => 'image/png',
            'logo_width' => 10,
            'logo_height' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->targets[RetainedObjectClass::BrandingLogo->value] = ['disk' => 'documents', 'path' => $logoKey];

        // Every factory-made document row gets the bytes its digest describes.
        RetentionScenario::storeFactoryOriginals();
    }

    private function insertTemplateVersion(int $workspaceId, int $revisionId, string $sha256): void
    {
        $templateId = DB::table('templates')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'workspace_id' => $workspaceId,
            'name' => 'Synthetic template',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $versionId = DB::table('template_versions')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'template_id' => $templateId,
            'version' => 1,
            'document_revision_id' => $revisionId,
            'field_schema' => '{}',
            'field_schema_sha256' => hash('sha256', '{}'),
            'recipients' => '[]',
            'consent_policy_version' => 'synthetic-consent-1',
            'render_settings' => '{}',
            'published_at' => now(),
            'created_at' => now(),
        ]);

        DB::table('template_version_documents')->insert([
            'template_version_id' => $versionId,
            'position' => 1,
            'document_revision_id' => $revisionId,
            'title' => 'Synthetic template',
            'sha256' => $sha256,
            'page_count' => 1,
            'first_page' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertUpload(
        int $workspaceId,
        string $path,
        bool $consumed = false,
        ?CarbonImmutable $expiresAt = null,
        string $bytes = 'synthetic upload',
    ): void {
        DB::table('contract_import_uploads')->insert([
            'public_id' => (string) Str::ulid(),
            'workspace_id' => $workspaceId,
            'file_name' => 'synthetic.pdf',
            'declared_bytes' => strlen($bytes),
            'disk' => 'documents',
            'path' => $path,
            'sha256' => hash('sha256', $bytes),
            'bytes' => strlen($bytes),
            'expires_at' => ($expiresAt ?? CarbonImmutable::now()->addDay())->toDateTimeString(),
            'uploaded_at' => now(),
            'consumed_at' => $consumed ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function deleteArtifactsOf(Envelope $envelope): void
    {
        foreach (DB::table('artifacts')->where('envelope_id', $envelope->getKey())->get(['disk', 'path']) as $artifact) {
            Storage::disk((string) $artifact->disk)->delete((string) $artifact->path);
        }
    }

    /**
     * @param  list<RetainedObjectClass>|null  $classes
     * @return array<string, RetainedObjectClassResult>
     */
    private function verifyObjects(?array $classes = null): array
    {
        $results = [];
        foreach (app(RetainedObjectVerifier::class)->verify($classes) as $result) {
            $results[$result->class->value] = $result;
        }

        return $results;
    }

    /**
     * Write the manifest for the instance as it now stands and run the drill against it, so a
     * failure can only come from the objects.
     *
     * @return array{int, string}
     */
    private function drill(): array
    {
        $path = sys_get_temp_dir().'/esign-inventory-manifest-'.bin2hex(random_bytes(6)).'.json';
        $this->beforeApplicationDestroyed(static function () use ($path): void {
            @unlink($path);
        });

        $manifests = app(BackupManifest::class);
        $manifests->write($path, $manifests->build());

        config(['esign.restore_drill' => true]);

        $exit = Artisan::call('esign:restore:verify', ['--manifest' => $path]);

        return [$exit, Artisan::output()];
    }
}

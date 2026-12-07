<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * Every reference to a stored object that this application retains, by class, with the digest
 * each reference recorded and an explicit exemption where the bytes are gone on purpose.
 *
 * ## Read through the query builder, never Eloquent
 *
 * A soft-deleted document, template or envelope still holds its bytes: a soft delete is meant to
 * be reversible (docs/BLOB_STORAGE.md). The `SoftDeletes` scope would hide exactly those rows,
 * and a restore that lost their objects would pass. Every query here therefore reads the table
 * directly, and an exemption is only ever taken from a column that the code removing the bytes
 * wrote ({@see RetentionExemption}).
 *
 * ## What each class expects
 *
 * The expected digest is the one the *referencing* row recorded. An envelope's document is
 * expected to hash to `envelopes.document_sha256`, the digest the envelope was sent with, rather
 * than to whatever its revision row says now (for a set of documents, each member to the digest
 * its member row snapshotted, since `document_sha256` is then the set's digest); a template
 * version document to the digest its version snapshotted. A reference row that disagrees with its revision therefore fails, as it
 * should: one of the two is not what was signed or published.
 *
 * ## Streaming
 *
 * Each class is read in id order, a chunk at a time, so a restore of a large instance never holds
 * every row in memory.
 */
final readonly class RetainedObjectInventory
{
    /**
     * Columns that name a stored object directly, and the class that reads each.
     *
     * The schema coverage test fails on a storage-key-shaped column missing from this list and
     * from its own explicit ignore list.
     *
     * @var array<string, array{class: RetainedObjectClass, columns: list<string>}>
     */
    public const STORAGE_COLUMNS = [
        'documents' => ['class' => RetainedObjectClass::OriginalUpload, 'columns' => ['original_disk', 'original_path', 'original_sha256']],
        'document_revisions' => ['class' => RetainedObjectClass::DocumentRevision, 'columns' => ['disk', 'path', 'sha256']],
        'contract_imported_records' => ['class' => RetainedObjectClass::ImportedContract, 'columns' => ['disk', 'path', 'sha256']],
        'contract_import_uploads' => ['class' => RetainedObjectClass::ContractImportUpload, 'columns' => ['disk', 'path', 'sha256']],
        'workspace_brandings' => ['class' => RetainedObjectClass::BrandingLogo, 'columns' => ['logo_storage_key', 'logo_sha256']],
        'artifacts' => ['class' => RetainedObjectClass::PublishedArtifact, 'columns' => ['disk', 'path', 'sha256']],
    ];

    /**
     * Tables that retain a document revision's object by reference, and the class that reads each.
     *
     * @var array<string, RetainedObjectClass>
     */
    public const REVISION_REFERENCES = [
        'template_versions' => RetainedObjectClass::TemplateDocument,
        'template_version_documents' => RetainedObjectClass::TemplateDocument,
        'envelopes' => RetainedObjectClass::EnvelopeDocument,
        'envelope_documents' => RetainedObjectClass::EnvelopeDocument,
    ];

    private const CHUNK = 500;

    public function __construct(
        private ConnectionInterface $db,
        private Repository $config,
    ) {}

    /**
     * Every reference of one class, exempt ones included.
     *
     * @return iterable<RetainedObject>
     */
    public function references(RetainedObjectClass $class, ?CarbonImmutable $now = null): iterable
    {
        $now ??= CarbonImmutable::now();

        return match ($class) {
            RetainedObjectClass::OriginalUpload => $this->originalUploads(),
            RetainedObjectClass::DocumentRevision => $this->documentRevisions(),
            RetainedObjectClass::TemplateDocument => $this->templateDocuments(),
            RetainedObjectClass::EnvelopeDocument => $this->envelopeDocuments(),
            RetainedObjectClass::ImportedContract => $this->importedContracts(),
            RetainedObjectClass::ContractImportUpload => $this->contractImportUploads($now),
            RetainedObjectClass::BrandingLogo => $this->brandingLogos(),
            RetainedObjectClass::PublishedArtifact => $this->publishedArtifacts(),
        };
    }

    /** @return iterable<RetainedObject> */
    private function originalUploads(): iterable
    {
        $rows = $this->db->table('documents')
            ->join('workspaces', 'workspaces.id', '=', 'documents.workspace_id')
            ->select([
                'documents.id',
                'documents.public_id',
                'documents.original_disk',
                'documents.original_path',
                'documents.original_sha256',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($rows, 'documents.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::OriginalUpload,
                'document '.$row->public_id,
                (string) $row->original_disk,
                (string) $row->original_path,
                self::digest($row->original_sha256),
                workspace: (string) $row->workspace_public_id,
            );
        }
    }

    /** @return iterable<RetainedObject> */
    private function documentRevisions(): iterable
    {
        $rows = $this->revisionQuery('document_revisions')
            ->select([
                'document_revisions.id',
                'document_revisions.public_id',
                'document_revisions.kind',
                'document_revisions.disk',
                'document_revisions.path',
                'document_revisions.sha256',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($rows, 'document_revisions.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::DocumentRevision,
                $row->kind.' revision '.$row->public_id,
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                workspace: (string) $row->workspace_public_id,
            );
        }
    }

    /** @return iterable<RetainedObject> */
    private function templateDocuments(): iterable
    {
        $versions = $this->revisionQuery('template_versions')
            ->select([
                'template_versions.id',
                'template_versions.public_id',
                'document_revisions.disk',
                'document_revisions.path',
                'document_revisions.sha256',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($versions, 'template_versions.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::TemplateDocument,
                'template version '.$row->public_id,
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                workspace: (string) $row->workspace_public_id,
            );
        }

        $members = $this->revisionQuery('template_version_documents')
            ->join('template_versions', 'template_versions.id', '=', 'template_version_documents.template_version_id')
            ->select([
                'template_version_documents.id',
                'template_version_documents.position',
                'template_version_documents.sha256',
                'template_versions.public_id as version_public_id',
                'document_revisions.disk',
                'document_revisions.path',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($members, 'template_version_documents.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::TemplateDocument,
                sprintf('template version %s document %d', $row->version_public_id, $row->position),
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                workspace: (string) $row->workspace_public_id,
            );
        }
    }

    /**
     * The documents of every envelope, soft-deleted ones included: retention never removes an
     * envelope's source revisions (only its artifacts), and the unreferenced-document pass keeps
     * any revision an envelope row still names.
     *
     * @return iterable<RetainedObject>
     */
    private function envelopeDocuments(): iterable
    {
        $envelopes = $this->revisionQuery('envelopes')
            ->select([
                'envelopes.id',
                'envelopes.public_id',
                'envelopes.state',
                'envelopes.document_sha256',
                'document_revisions.disk',
                'document_revisions.path',
                'workspaces.public_id as workspace_public_id',
            ])
            ->selectSub(
                $this->db->table('envelope_documents as members')
                    ->selectRaw('count(*)')
                    ->whereColumn('members.envelope_id', 'envelopes.id'),
                'member_count',
            )
            ->selectSub(
                $this->db->table('envelope_documents as members')
                    ->select('members.sha256')
                    ->whereColumn('members.envelope_id', 'envelopes.id')
                    ->whereColumn('members.document_revision_id', 'envelopes.document_revision_id')
                    ->orderBy('members.position')
                    ->limit(1),
                'member_sha256',
            );

        foreach ($this->stream($envelopes, 'envelopes.id') as $row) {
            // With one document, `document_sha256` is that document's digest. With several it is
            // the set's digest (DocumentSet::digest()), which no single object hashes to: the
            // revision the envelope row names is then expected to match the digest its member
            // row snapshotted, and every member is checked on its own below. A row naming a
            // revision that is not one of its members keeps the set digest, and so fails.
            $expected = (int) $row->member_count > 1 && $row->member_sha256 !== null
                ? $row->member_sha256
                : $row->document_sha256;

            yield new RetainedObject(
                RetainedObjectClass::EnvelopeDocument,
                sprintf('%s envelope %s', $row->state, $row->public_id),
                (string) $row->disk,
                (string) $row->path,
                self::digest($expected),
                workspace: (string) $row->workspace_public_id,
            );
        }

        $members = $this->revisionQuery('envelope_documents')
            ->join('envelopes', 'envelopes.id', '=', 'envelope_documents.envelope_id')
            ->select([
                'envelope_documents.id',
                'envelope_documents.public_id',
                'envelope_documents.sha256',
                'envelopes.state',
                'envelopes.public_id as envelope_public_id',
                'document_revisions.disk',
                'document_revisions.path',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($members, 'envelope_documents.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::EnvelopeDocument,
                sprintf('%s envelope %s document %s', $row->state, $row->envelope_public_id, $row->public_id),
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                workspace: (string) $row->workspace_public_id,
            );
        }
    }

    /** @return iterable<RetainedObject> */
    private function importedContracts(): iterable
    {
        $rows = $this->db->table('contract_imported_records')
            ->join('workspaces', 'workspaces.id', '=', 'contract_imported_records.workspace_id')
            ->select([
                'contract_imported_records.id',
                'contract_imported_records.public_id',
                'contract_imported_records.disk',
                'contract_imported_records.path',
                'contract_imported_records.sha256',
                'contract_imported_records.bytes_purged_at',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($rows, 'contract_imported_records.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::ImportedContract,
                'imported record '.$row->public_id,
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                $row->bytes_purged_at !== null ? RetentionExemption::ImportedBytesPurged : null,
                (string) $row->workspace_public_id,
            );
        }
    }

    /**
     * Uploads whose bytes arrived. One that has none yet names no object; one that was imported
     * is the imported record's object; one that expired unused is reclaimable.
     *
     * @return iterable<RetainedObject>
     */
    private function contractImportUploads(CarbonImmutable $now): iterable
    {
        $rows = $this->db->table('contract_import_uploads')
            ->join('workspaces', 'workspaces.id', '=', 'contract_import_uploads.workspace_id')
            ->whereNotNull('contract_import_uploads.uploaded_at')
            ->whereNotNull('contract_import_uploads.sha256')
            ->whereNotNull('contract_import_uploads.disk')
            ->whereNotNull('contract_import_uploads.path')
            ->select([
                'contract_import_uploads.id',
                'contract_import_uploads.public_id',
                'contract_import_uploads.disk',
                'contract_import_uploads.path',
                'contract_import_uploads.sha256',
                'contract_import_uploads.expires_at',
                'contract_import_uploads.consumed_at',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($rows, 'contract_import_uploads.id') as $row) {
            $exemption = match (true) {
                $row->consumed_at !== null => RetentionExemption::UploadConsumed,
                CarbonImmutable::parse((string) $row->expires_at)->lessThanOrEqualTo($now) => RetentionExemption::UploadExpired,
                default => null,
            };

            yield new RetainedObject(
                RetainedObjectClass::ContractImportUpload,
                'import upload '.$row->public_id,
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                $exemption,
                (string) $row->workspace_public_id,
            );
        }
    }

    /**
     * The logo is stored on the documents disk; the row records the key, not the disk.
     *
     * @return iterable<RetainedObject>
     */
    private function brandingLogos(): iterable
    {
        $disk = (string) $this->config->get('esign.documents.disk', 'documents');

        $rows = $this->db->table('workspace_brandings')
            ->join('workspaces', 'workspaces.id', '=', 'workspace_brandings.workspace_id')
            ->whereNotNull('workspace_brandings.logo_storage_key')
            ->select([
                'workspace_brandings.id',
                'workspace_brandings.logo_storage_key',
                'workspace_brandings.logo_sha256',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($rows, 'workspace_brandings.id') as $row) {
            yield new RetainedObject(
                RetainedObjectClass::BrandingLogo,
                'logo of workspace '.$row->workspace_public_id,
                $disk,
                (string) $row->logo_storage_key,
                self::digest($row->logo_sha256),
                workspace: (string) $row->workspace_public_id,
            );
        }
    }

    /**
     * The same rows, and the same exemptions, as `ArtifactIntegrityVerifier` reads.
     *
     * @return iterable<RetainedObject>
     */
    private function publishedArtifacts(): iterable
    {
        $rows = $this->db->table('artifacts')
            ->join('envelopes', 'envelopes.id', '=', 'artifacts.envelope_id')
            ->join('workspaces', 'workspaces.id', '=', 'envelopes.workspace_id')
            ->select([
                'artifacts.id',
                'artifacts.public_id',
                'artifacts.kind',
                'artifacts.disk',
                'artifacts.path',
                'artifacts.sha256',
                'artifacts.published_at',
                'envelopes.deleted_at as envelope_deleted_at',
                'envelopes.purge_decided_at as envelope_purge_decided_at',
                'workspaces.public_id as workspace_public_id',
            ]);

        foreach ($this->stream($rows, 'artifacts.id') as $row) {
            $exemption = match (true) {
                $row->envelope_purge_decided_at !== null => RetentionExemption::PurgeDecided,
                $row->envelope_deleted_at !== null => RetentionExemption::EnvelopeRetired,
                $row->published_at === null => RetentionExemption::Unpublished,
                default => null,
            };

            yield new RetainedObject(
                RetainedObjectClass::PublishedArtifact,
                $row->kind.' artifact '.$row->public_id,
                (string) $row->disk,
                (string) $row->path,
                self::digest($row->sha256),
                $exemption,
                (string) $row->workspace_public_id,
            );
        }
    }

    /**
     * A table joined to the revision it references and that revision's workspace.
     */
    private function revisionQuery(string $table): Builder
    {
        $query = $this->db->table($table);

        if ($table !== 'document_revisions') {
            $query->join('document_revisions', 'document_revisions.id', '=', $table.'.document_revision_id');
        }

        return $query
            ->join('documents', 'documents.id', '=', 'document_revisions.document_id')
            ->join('workspaces', 'workspaces.id', '=', 'documents.workspace_id');
    }

    /**
     * @return iterable<stdClass>
     */
    private function stream(Builder $query, string $idColumn): iterable
    {
        /** @var iterable<stdClass> */
        return $query->lazyById(self::CHUNK, $idColumn, 'id');
    }

    private static function digest(mixed $value): ?string
    {
        $digest = strtolower(trim((string) $value));

        return $digest === '' ? null : $digest;
    }
}

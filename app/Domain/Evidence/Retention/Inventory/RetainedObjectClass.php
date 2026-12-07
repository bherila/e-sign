<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;

/**
 * Every kind of stored object this application keeps, named by the rows that keep it.
 *
 * A class is a reason an object must exist, not a storage prefix: one object can belong to
 * several classes (a review revision is a document revision, and the document a template
 * version or an envelope was built from), and a restore that lost it fails every class that
 * retains it. {@see RetainedObjectInventory} lists the references for each class, with the
 * digest each reference recorded, and {@see RetainedObjectVerifier} reads them back.
 *
 * Adding a table or column that names a stored object means adding it here.
 * `tests/Feature/Evidence/Retention/RetainedObjectInventoryTest.php` walks the live schema and
 * fails for any storage-key-shaped column, or any reference to `document_revisions`, that no
 * class maps and no entry there explicitly ignores (docs/BLOB_STORAGE.md, "Make an unmapped
 * column a test failure").
 */
enum RetainedObjectClass: string
{
    /** `documents.original_*`: the upload, byte for byte, as the sender gave it. */
    case OriginalUpload = 'original_upload';

    /** `document_revisions`: the original and the reviewed (normalized) revision of each document. */
    case DocumentRevision = 'document_revision';

    /** The revisions `template_versions` and `template_version_documents` snapshot. */
    case TemplateDocument = 'template_document';

    /**
     * The revisions `envelopes` and `envelope_documents` were sent with: what a pending
     * envelope's signers are shown, and what a completed one was sealed from.
     */
    case EnvelopeDocument = 'envelope_document';

    /** `contract_imported_records`: an agreement executed elsewhere, kept byte for byte. */
    case ImportedContract = 'imported_contract';

    /** `contract_import_uploads` that hold bytes and are still waiting to be imported. */
    case ContractImportUpload = 'contract_import_upload';

    /** `workspace_brandings.logo_*`: the logo shown on signing pages and mail. */
    case BrandingLogo = 'branding_logo';

    /**
     * `artifacts`: executed PDFs, completion reports and evidence bundles.
     *
     * Listed so the inventory is complete, but read back by {@see ArtifactIntegrityVerifier},
     * which also re-validates each seal; the restore drill does not read them twice.
     */
    case PublishedArtifact = 'published_artifact';

    public function label(): string
    {
        return match ($this) {
            self::OriginalUpload => 'original uploads',
            self::DocumentRevision => 'document revisions (original and reviewed)',
            self::TemplateDocument => 'template documents',
            self::EnvelopeDocument => 'envelope documents (pending and completed)',
            self::ImportedContract => 'imported contract files',
            self::ContractImportUpload => 'contract import uploads awaiting import',
            self::BrandingLogo => 'workspace logos',
            self::PublishedArtifact => 'published artifacts',
        };
    }

    /**
     * Whether {@see RetainedObjectVerifier} reads this class, or the artifact verifier does.
     */
    public function readByArtifactVerifier(): bool
    {
        return $this === self::PublishedArtifact;
    }

    /**
     * The classes {@see RetainedObjectVerifier} reads during a restore drill.
     *
     * @return list<self>
     */
    public static function blobClasses(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $class): bool => ! $class->readByArtifactVerifier(),
        ));
    }
}

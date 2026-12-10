<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

use App\Domain\Evidence\Retention\BlobPurger;

/**
 * Why a reference that names an object is not expected to find it.
 *
 * Each case is material this application removes, or stops needing, on purpose. They are
 * explicit rather than filtered out of the inventory so that a restore report can say how
 * much it did not check and why: a correctly applied retention policy must not read as data
 * loss, and a skipped reference must not read as a verified one.
 *
 * Nothing here is inferred from the object store. Every exemption is a fact recorded on a row
 * by the code that removed, or will remove, the bytes.
 */
enum RetentionExemption: string
{
    /**
     * The blob purge recorded its decision to destroy the envelope's artifacts
     * (`envelopes.purge_decided_at`), whether or not it has finished ({@see BlobPurger}).
     *
     * There is deliberately no exemption for a soft-deleted envelope. `deleted_at` only
     * schedules the bytes for removal, and the grace period, a hold or a contract correction can
     * still keep them; until the purge decides, they must be there ({@see PublishedArtifactRule}).
     */
    case PurgeDecided = 'purge_decided';

    /** An artifact row that was never published; no reader is entitled to its object yet. */
    case Unpublished = 'unpublished';

    /** Retention removed an imported record's bytes (`contract_imported_records.bytes_purged_at`). */
    case ImportedBytesPurged = 'imported_bytes_purged';

    /** The upload was imported: its bytes are the imported record's object, checked in that class. */
    case UploadConsumed = 'upload_consumed';

    /** The upload expired without being imported; nothing can read it, and retention may reclaim it. */
    case UploadExpired = 'upload_expired';

    public function describe(): string
    {
        return match ($this) {
            self::PurgeDecided => 'envelope artifacts purged or being purged',
            self::Unpublished => 'artifact never published',
            self::ImportedBytesPurged => 'imported bytes purged by retention',
            self::UploadConsumed => 'upload already imported (checked as an imported contract file)',
            self::UploadExpired => 'upload expired without being imported',
        };
    }
}

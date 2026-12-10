<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\BlobPurger;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * Which published artifacts must still be readable, and why the others are not expected to be.
 *
 * The one rule both readers of `artifacts` share: {@see RetainedObjectInventory} (the restore
 * drill's inventory) and {@see ArtifactIntegrityVerifier} (`esign:artifacts:verify`, and the
 * artifact half of `esign:restore:verify`). They used to carry a copy each, and the copies said
 * different things about a soft-deleted envelope; `RetainedObjectInventoryTest` now checks the
 * two agree for every recorded state.
 *
 *  - `envelopes.purge_decided_at` set: exempt, {@see RetentionExemption::PurgeDecided}, whether
 *    the purge finished or was interrupted, and whatever `deleted_at` says now;
 *  - `artifacts.published_at` null: exempt, {@see RetentionExemption::Unpublished};
 *  - anything else: verified — bytes, recorded digest, and the seal where the kind carries one.
 *
 * ## Soft deletion is not an exemption
 *
 * `envelopes.deleted_at` says retention *scheduled* the bytes for removal, not that they were
 * removed. During the grace period the decision is reversible (clear `deleted_at`), a hold on
 * the envelope or its contract stops the purge, and a contract correction can keep the
 * envelope again; in each of those states the application still promises the bytes. Only the
 * purge's own durable decision, `purge_decided_at`, written under the envelope's lock before
 * the first object is deleted ({@see BlobPurger}), says they are gone or going. That decision
 * stands even if somebody later clears `deleted_at` by hand: the purge finishes what it decided.
 *
 * Neither the clock nor the object store creates an exemption. A missing object behind a
 * soft-deleted envelope with no decision is reported, never explained away: it is either a
 * loss, or a purge the database snapshot does not record (docs/operations/backups.md, "Missing
 * artifacts of a soft-deleted envelope").
 */
final class PublishedArtifactRule
{
    /**
     * Why this artifact is not expected to be readable, or null when it must be verified.
     *
     * Takes the raw column values, so a caller can pass a row from either query unchanged.
     */
    public static function exemption(mixed $publishedAt, mixed $purgeDecidedAt): ?RetentionExemption
    {
        return match (true) {
            $purgeDecidedAt !== null => RetentionExemption::PurgeDecided,
            $publishedAt === null => RetentionExemption::Unpublished,
            default => null,
        };
    }

    /**
     * Every artifact row, exempt ones included, joined to its envelope and workspace, with the
     * columns {@see exemption()} reads and the envelope state a report explains a finding with.
     *
     * Read through the query builder: the `SoftDeletes` scope on `envelopes` would hide exactly
     * the soft-deleted rows whose bytes must still be checked.
     */
    public static function rows(ConnectionInterface $db): Builder
    {
        return $db->table('artifacts')
            ->join('envelopes', 'envelopes.id', '=', 'artifacts.envelope_id')
            ->join('workspaces', 'workspaces.id', '=', 'envelopes.workspace_id')
            ->select([
                'artifacts.id',
                'artifacts.public_id',
                'artifacts.kind',
                'artifacts.disk',
                'artifacts.path',
                'artifacts.sha256',
                'artifacts.bytes',
                'artifacts.seal_key_id',
                'artifacts.seal_certificate_sha256',
                'artifacts.published_at',
                'envelopes.id as envelope_id',
                'envelopes.public_id as envelope_public_id',
                'envelopes.deleted_at as envelope_deleted_at',
                'envelopes.legal_hold_at as envelope_legal_hold_at',
                'envelopes.purge_decided_at as envelope_purge_decided_at',
                'workspaces.public_id as workspace_public_id',
            ]);
    }
}

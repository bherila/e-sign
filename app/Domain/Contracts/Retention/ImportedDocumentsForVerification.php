<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Retention;

use App\Domain\Evidence\Contracts\VerifiableDocuments;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Retention\VerifiableDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Imported documents, and the letters of recorded notices, for `esign:artifacts:verify`.
 *
 * Every `contract_imported_records` row whose bytes retention has not removed
 * (`bytes_purged_at` is null), with the contract its instrument is in. Read through the query
 * builder, so no model scope can hide a row, and streamed in id order with `lazyById()`, so a
 * large corpus is never held in memory at once.
 */
final readonly class ImportedDocumentsForVerification implements VerifiableDocuments
{
    public function __construct(private ConnectionInterface $db) {}

    public function forVerification(?string $workspacePublicId, ?CarbonImmutable $since): iterable
    {
        $query = $this->db->table('contract_imported_records')
            ->join('workspaces', 'workspaces.id', '=', 'contract_imported_records.workspace_id')
            // Left joins: a record is checked even if, against every invariant, no instrument names it.
            ->leftJoin('contract_instruments', 'contract_instruments.imported_record_id', '=', 'contract_imported_records.id')
            ->leftJoin('contracts', 'contracts.id', '=', 'contract_instruments.contract_id')
            ->whereNull('contract_imported_records.bytes_purged_at')
            ->select([
                'contract_imported_records.id',
                'contract_imported_records.public_id',
                'contract_imported_records.disk',
                'contract_imported_records.path',
                'contract_imported_records.sha256',
                'contracts.public_id as contract_public_id',
                'workspaces.public_id as workspace_public_id',
            ]);

        if ($workspacePublicId !== null) {
            $query->where('workspaces.public_id', $workspacePublicId);
        }

        if ($since !== null) {
            $query->where('contract_imported_records.imported_at', '>=', $since->toDateTimeString());
        }

        foreach ($query->lazyById(500, 'contract_imported_records.id', 'id') as $row) {
            yield new VerifiableDocument(
                ArtifactStorageKey::IMPORTED_KIND,
                (string) $row->public_id,
                'contract',
                (string) ($row->contract_public_id ?? 'none'),
                (string) $row->workspace_public_id,
                (string) $row->disk,
                (string) $row->path,
                (string) $row->sha256,
            );
        }
    }
}

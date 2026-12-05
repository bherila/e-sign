<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Contracts\Enums\SourceVerification;
use App\Domain\Contracts\Models\ImportedRecord;
use Carbon\CarbonImmutable;

/**
 * Synthetic documents and request bodies for import tests. Every PDF here is a few bytes of
 * made-up content behind a `%PDF-` header: an import never parses one, so nothing more is needed,
 * and nothing real is in the repository (AGENTS.md).
 */
final class ImportScenario
{
    public static function pdf(string $marker = 'synthetic'): string
    {
        return "%PDF-1.7\n% Synthetic imported agreement: {$marker}\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";
    }

    /**
     * A JSON import body with an inline document.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function body(string $sourceId, array $overrides = [], ?string $pdf = null): array
    {
        return $overrides + [
            'kind' => 'original',
            'executed_date' => '2025-01-10',
            'effective_date' => '2025-02-01',
            'title' => 'Synthetic imported services agreement',
            'counterparties' => [['name' => 'Avery Example', 'email' => 'avery@example.test']],
            'document' => base64_encode($pdf ?? self::pdf($sourceId)),
            'file_name' => 'synthetic-'.$sourceId.'.pdf',
            'source_system' => 'legacy-dms',
            'source_id' => $sourceId,
            'note' => 'Synthetic import',
        ];
    }

    /**
     * A bare imported record, for a test that builds instruments by hand and needs one to name.
     * No bytes are stored: nothing here reads them.
     */
    public static function record(int $workspaceId, string $sourceId): ImportedRecord
    {
        $sha256 = hash('sha256', self::pdf($sourceId));

        return ImportedRecord::query()->create([
            'workspace_id' => $workspaceId,
            'disk' => 'documents',
            'path' => 'imported/synthetic/imported_pdf-'.$sha256.'.pdf',
            'sha256' => $sha256,
            'bytes' => strlen(self::pdf($sourceId)),
            'source_system' => 'tests',
            'source_id' => $sourceId,
            'verification' => SourceVerification::Unverifiable,
            'fingerprint' => ['document_sha256' => $sha256],
            'imported_by_type' => 'system',
            'imported_by_label' => 'tests',
            'imported_at' => CarbonImmutable::now(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Import\ManifestImporter;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * `POST /api/v1/contracts/import/manifests`: lines sharing a reference become one contract in date
 * order, each line reports its own outcome, and re-running the manifest changes nothing.
 */
final class ContractImportManifestTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_lines_sharing_a_reference_become_one_contract_in_date_order(): void
    {
        $lines = [
            $this->line('M-amend-2', ['kind' => 'amendment', 'contract_reference' => 'SYN-M1', 'executed_date' => '2025-09-01']),
            $this->line('M-original', [
                'kind' => 'original',
                'contract_reference' => 'SYN-M1',
                'executed_date' => '2025-01-10',
                'title' => 'Synthetic master agreement',
                'counterparties' => [['name' => 'Blake Example', 'email' => 'blake@example.test']],
            ]),
            $this->line('M-amend-1', ['kind' => 'amendment', 'contract_reference' => 'SYN-M1', 'executed_date' => '2025-04-01', 'restates' => true]),
            $this->line('M-other', ['kind' => 'original', 'contract_reference' => 'SYN-M2', 'executed_date' => '2025-02-02', 'title' => 'Synthetic second agreement']),
            $this->line('M-bad', ['kind' => 'amendment', 'contract_reference' => 'SYN-M1', 'executed_date' => 'not a date']),
            ['source_system' => 'legacy-dms', 'source_id' => 'M-missing', 'kind' => 'original', 'executed_date' => '2025-01-01', 'title' => 'X', 'document_id' => '01JA0000000000000000000000'],
        ];

        $response = $this->manifest($lines)
            ->assertOk()
            ->assertJsonPath('summary', ['created' => 2, 'attached' => 2, 'already_imported' => 0, 'error' => 2]);

        $results = $response->json('lines');
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($results, 'line'));
        $this->assertSame(['attached', 'created', 'attached', 'created', 'error', 'error'], array_column($results, 'outcome'));
        $this->assertEquals(['system' => 'legacy-dms', 'id' => 'M-amend-2'], $results[0]['source']);
        $this->assertSame('validation_failed', $results[4]['error']['code']);
        $this->assertArrayHasKey('executed_date', $results[4]['error']['details']['fields']);
        $this->assertSame('not_found', $results[5]['error']['code']);
        $this->assertSame($results[0]['contract_id'], $results[1]['contract_id']);
        $this->assertSame($results[0]['contract_id'], $results[2]['contract_id']);
        $this->assertNotSame($results[0]['contract_id'], $results[3]['contract_id']);

        $contract = Contract::query()->where('reference', 'SYN-M1')->sole();
        $this->assertSame('Synthetic master agreement', $contract->title);
        $this->assertSame([], $contract->raisedFlags());

        $order = $contract->instruments()->orderBy('sequence')->with('importedRecord')->get()
            ->map(static fn (ContractInstrument $instrument): string => (string) $instrument->importedRecord?->source_id)
            ->all();
        $this->assertSame(['M-original', 'M-amend-1', 'M-amend-2'], $order);

        $this->assertSame(1, AuditEvent::query()->where('action', ManifestImporter::MANIFEST_IMPORTED)->count());

        // Re-running the same manifest changes nothing.
        $records = ImportedRecord::query()->count();
        $audits = AuditEvent::query()->where('action', 'like', 'contracts.%')->count();

        $this->manifest($lines)
            ->assertOk()
            ->assertJsonPath('summary', ['created' => 0, 'attached' => 0, 'already_imported' => 4, 'error' => 2]);

        $this->assertSame($records, ImportedRecord::query()->count());
        $this->assertSame($audits, AuditEvent::query()->where('action', 'like', 'contracts.%')->count());
        $this->assertSame(2, Contract::query()->count());
    }

    public function test_a_group_without_an_original_is_flagged_and_takes_its_title_from_any_line(): void
    {
        $this->manifest([
            $this->line('N-renewal', ['kind' => 'renewal', 'contract_reference' => 'SYN-N', 'executed_date' => '2025-12-01']),
            $this->line('N-amend', ['kind' => 'amendment', 'contract_reference' => 'SYN-N', 'executed_date' => '2025-06-01', 'title' => 'Synthetic agreement without its original']),
        ])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.attached', 1);

        $contract = Contract::query()->sole();
        $this->assertSame('Synthetic agreement without its original', $contract->title);
        $this->assertSame(['original_not_on_file'], array_keys($contract->raisedFlags()));
    }

    public function test_a_csv_manifest_reads_the_same_way(): void
    {
        $original = $this->upload('C-original');
        $amendment = $this->upload('C-amend');

        $csv = "\xEF\xBB\xBFkind,contract_reference,executed_date,effective_date,title,counterparties,document_id,source_system,source_id,terms.term_end\n"
            ."amendment,SYN-CSV,2025-05-01,,,,{$amendment},legacy-dms,C-amend,\n"
            ."original,SYN-CSV,2025-01-10,2025-02-01,\"Synthetic CSV agreement, with a comma\",\"Casey Example <casey@example.test>; Dana Example\",{$original},legacy-dms,C-original,2027-01-31\n";

        $response = $this->call('POST', '/api/v1/contracts/import/manifests', [], [], [], $this->server() + ['CONTENT_TYPE' => 'text/csv'], $csv)
            ->assertOk()
            ->assertJsonPath('summary.created', 1)
            ->assertJsonPath('summary.attached', 1);

        $this->assertSame(['attached', 'created'], array_column($response->json('lines'), 'outcome'));

        $contract = Contract::query()->sole();
        $this->assertSame('Synthetic CSV agreement, with a comma', $contract->title);
        $this->assertEquals([
            ['name' => 'Casey Example', 'email' => 'casey@example.test'],
            ['name' => 'Dana Example', 'email' => null],
        ], $contract->counterparties);
        $this->assertSame('2027-01-31', $contract->current_term_end);

        $this->call('POST', '/api/v1/contracts/import/manifests', [], [], [], $this->server() + ['CONTENT_TYPE' => 'text/csv'], "kind,efective_date\noriginal,2025-01-01\n")
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['manifest']]]]);
    }

    public function test_a_manifest_is_bounded_and_refuses_inline_documents(): void
    {
        $this->manifest([])->assertUnprocessable();

        $this->manifest(array_fill(0, ManifestImporter::MAX_LINES + 1, ['kind' => 'original']))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['lines']]]]);

        $this->manifest([ImportScenario::body('INLINE')])
            ->assertOk()
            ->assertJsonPath('lines.0.outcome', 'error')
            ->assertJsonPath('lines.0.error.code', 'validation_failed');

        $this->postJson('/api/v1/contracts/import/manifests', ['lines' => [$this->line('S-1', [])]], NativeApiScenario::headers($this->scenario->credential([Scope::ContractsRead])))
            ->assertForbidden();

        $this->assertSame(0, ImportedRecord::query()->count());
    }

    /**
     * A manifest line naming a freshly uploaded document.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function line(string $sourceId, array $overrides): array
    {
        return $overrides + [
            'kind' => 'original',
            'executed_date' => '2025-01-10',
            'title' => 'Synthetic manifest agreement',
            'document_id' => $this->upload($sourceId),
            'source_system' => 'legacy-dms',
            'source_id' => $sourceId,
        ];
    }

    private function upload(string $marker): string
    {
        $pdf = ImportScenario::pdf($marker);
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => $marker.'.pdf', 'file_size' => strlen($pdf)], $this->server(asHeaders: true))
            ->assertCreated();

        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

        return (string) $issued->json('document_id');
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function manifest(array $lines): TestResponse
    {
        return $this->postJson('/api/v1/contracts/import/manifests', ['lines' => $lines], $this->server(asHeaders: true));
    }

    /**
     * @return array<string, string>
     */
    private function server(bool $asHeaders = false): array
    {
        $headers = NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite]));

        if ($asHeaders) {
            return $headers;
        }

        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }
}

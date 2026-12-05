<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ContractScenario;
use Tests\Support\DocumentWorkspace;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Importing from the contracts pages: owners, admins and senders import, the auditor reads what
 * was imported and nothing more, and an outsider finds nothing.
 */
final class ContractImportPagesTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private User $auditor;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
        $this->auditor = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor);
        $this->sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);
    }

    public function test_the_form_is_for_roles_that_manage_contracts(): void
    {
        $contract = ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));
        $url = $this->base().'/import?contract='.$contract->public_id;

        foreach ([WorkspaceRole::Owner, WorkspaceRole::Admin, WorkspaceRole::Sender] as $role) {
            $html = (string) $this->actingAs(DocumentWorkspace::memberOf($this->scenario->workspace, $role))
                ->get($url)
                ->assertOk()
                ->assertSee('id="contract-import"', false)
                ->getContent();

            $this->assertSame(1, preg_match('/data-page="([^"]*)"/D', $html, $match));
            $page = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($contract->public_id, $page['preselectedContract']);
            $this->assertSame([$contract->public_id], array_column($page['contracts'], 'id'));
            $this->assertSame('Imported — not executed here', $page['label']);
        }

        $this->actingAs($this->auditor)->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();

        // The list and the detail offer it to the same roles.
        $this->actingAs($this->sender)->getJson($this->base().'/'.$contract->public_id)
            ->assertJsonPath('importUrl', url($url));
        $this->actingAs($this->auditor)->getJson($this->base().'/'.$contract->public_id)
            ->assertJsonPath('importUrl', null);
    }

    public function test_the_contract_the_page_was_opened_from_is_offered_even_beyond_the_most_recent(): void
    {
        $old = ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));
        $now = now()->toDateTimeString();

        DB::table('contracts')->insert(array_map(fn (int $index): array => [
            'public_id' => (string) Str::ulid(),
            'workspace_id' => $this->scenario->workspace->getKey(),
            'title' => 'Synthetic later contract '.$index,
            'counterparties' => '[]',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, 500)));

        $theirs = ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));

        $page = $this->importPage('?contract='.$old->public_id);
        $this->assertSame($old->public_id, $page['preselectedContract']);
        $this->assertCount(501, $page['contracts']);
        $this->assertContains($old->public_id, array_column($page['contracts'], 'id'));

        // Another workspace's contract is never offered, preselected or not.
        $page = $this->importPage('?contract='.$theirs->public_id);
        $this->assertNull($page['preselectedContract']);
        $this->assertCount(500, $page['contracts']);
        $this->assertNotContains($theirs->public_id, array_column($page['contracts'], 'id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function importPage(string $query): array
    {
        $html = (string) $this->actingAs($this->sender)->get($this->base().'/import'.$query)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-page="([^"]*)"/D', $html, $match));

        return json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_sender_imports_a_pdf_and_the_contract_page_shows_it_as_imported(): void
    {
        $pdf = ImportScenario::pdf('page upload');

        $response = $this->actingAs($this->sender)
            ->post($this->base().'/import', [
                'file' => UploadedFile::fake()->createWithContent('synthetic-scan.pdf', $pdf),
                'kind' => 'original',
                'executed_date' => '2025-01-10',
                'effective_date' => '',
                'title' => 'Synthetic page import',
                'counterparties' => [['name' => 'Avery Example', 'email' => 'Avery@Example.test']],
                'note' => 'Combined scan of the original and its amendment',
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('outcome', 'created')
            ->assertJsonPath('verification', 'unverifiable');

        $record = ImportedRecord::query()->sole();
        $this->assertSame('web-upload', $record->source_system);
        $this->assertSame(hash('sha256', $pdf), $record->source_id);
        $this->assertSame('synthetic-scan.pdf', $record->file_name);
        $this->assertSame('user', $record->imported_by_type);
        $this->assertSame($pdf, Storage::disk('documents')->get($record->path));

        $contract = Contract::query()->sole();
        $this->assertSame(url($this->base().'/'.$contract->public_id), $response->json('contractUrl'));
        $this->assertEquals([['name' => 'Avery Example', 'email' => 'avery@example.test']], $contract->counterparties);

        $instrument = $contract->instruments()->sole();
        $download = url($this->base().'/'.$contract->public_id.'/instruments/'.$instrument->public_id.'/document');

        $this->actingAs($this->auditor)
            ->getJson($this->base().'/'.$contract->public_id)
            ->assertOk()
            ->assertJsonPath('contract.instruments.0.source_label', 'Imported — not executed here')
            ->assertJsonPath('contract.instruments.0.imported_record.verification', 'unverifiable')
            ->assertJsonPath('contract.instruments.0.imported_record.embedded_signatures', 'not_validated')
            ->assertJsonPath('sources.'.$instrument->public_id.'.url', $download)
            ->assertJsonPath('sources.'.$instrument->public_id.'.download', true);

        // The auditor reads the document; nobody outside does.
        $read = $this->actingAs($this->auditor)->get($download)->assertOk();
        $this->assertSame($pdf, $read->streamedContent());
        $this->actingAs(User::factory()->create())->get($download)->assertNotFound();

        // The same file again, with the same details, is a repeat.
        $this->actingAs($this->sender)
            ->post($this->base().'/import', [
                'file' => UploadedFile::fake()->createWithContent('renamed.pdf', $pdf),
                'kind' => 'original',
                'executed_date' => '2025-01-10',
                'title' => 'Synthetic page import',
                'counterparties' => [['name' => 'Avery Example', 'email' => 'avery@example.test']],
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('outcome', 'already_imported');

        $this->assertSame(1, ImportedRecord::query()->count());
    }

    public function test_a_non_original_is_filed_under_an_existing_contract_and_refusals_read_like_the_api(): void
    {
        $contract = ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));

        $this->actingAs($this->sender)
            ->post($this->base().'/import', [
                'file' => UploadedFile::fake()->createWithContent('renewal.pdf', ImportScenario::pdf('renewal')),
                'kind' => 'renewal',
                'executed_date' => '2027-01-01',
                'contract_id' => $contract->public_id,
                'source_system' => 'legacy-dms',
                'source_id' => 'REN-1',
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('outcome', 'attached')
            ->assertJsonPath('contractId', $contract->public_id);

        $this->actingAs($this->sender)
            ->post($this->base().'/import', [
                'file' => UploadedFile::fake()->createWithContent('amendment.pdf', ImportScenario::pdf('amendment')),
                'kind' => 'amendment',
                'executed_date' => '2027-02-01',
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['contract_id']]]]);

        $this->actingAs($this->sender)
            ->post($this->base().'/import', [
                'file' => UploadedFile::fake()->createWithContent('picture.pdf', 'GIF89a not a pdf'),
                'kind' => 'original',
                'executed_date' => '2027-02-01',
                'title' => 'Synthetic',
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['document']]]]);

        // Sniffed server-side, whatever the name says: HTML carrying a PDF marker is not a PDF.
        $this->actingAs($this->sender)
            ->post($this->base().'/import', [
                'file' => $this->realUpload('disguised.pdf', "<html><body>\n%PDF-1.7</body></html>\n"),
                'kind' => 'original',
                'executed_date' => '2027-02-01',
                'title' => 'Synthetic',
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'Only a PDF can be imported. The file you sent is not a PDF.']);

        $this->actingAs($this->sender)
            ->post($this->base().'/import', ['kind' => 'original'], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->actingAs($this->auditor)
            ->post($this->base().'/import', [
                'file' => UploadedFile::fake()->createWithContent('renewal.pdf', ImportScenario::pdf('auditor')),
                'kind' => 'original',
                'executed_date' => '2027-01-01',
                'title' => 'Synthetic',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(1, ImportedRecord::query()->count());
    }

    public function test_a_document_signed_here_has_no_imported_download(): void
    {
        $contract = ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));
        $instrument = $contract->instruments()->sole();

        $this->actingAs($this->auditor)
            ->get($this->base().'/'.$contract->public_id.'/instruments/'.$instrument->public_id.'/document')
            ->assertNotFound();

        $this->actingAs($this->auditor)
            ->getJson($this->base().'/'.$contract->public_id)
            ->assertJsonPath('contract.instruments.0.source_label', 'Signed here')
            ->assertJsonPath('sources.'.$instrument->public_id.'.download', false);
    }

    /**
     * A file uploaded as a browser would send it. A fake upload reports the type its extension
     * implies; this one is sniffed from its content, as in production.
     */
    private function realUpload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'import-');
        file_put_contents((string) $path, $content);

        return new UploadedFile((string) $path, $name, null, null, true);
    }

    private function base(): string
    {
        return '/workspaces/'.$this->scenario->workspace->public_id.'/contracts';
    }
}

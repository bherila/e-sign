<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\History\HistoryFlags;
use App\Domain\Contracts\Import\ContractImporter;
use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Import\ImportOutcome;
use App\Domain\Contracts\Import\ImportRefused;
use App\Domain\Contracts\Import\ImportRequestParser;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractImportUpload;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Preparation\Documents\Models\Document;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractScenario;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\Support\SyntheticConsumer\InMemoryObjectStore;
use Tests\TestCase;

/**
 * `POST /api/v1/contracts/import`, upload-first, and reading an imported document back: every
 * kind, linking by id and by reference, idempotency, the three verification states, the history
 * flags, and the scopes.
 */
final class ContractImportApiTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC', 'esign.contracts.expiring_lead_days' => 30]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_an_original_starts_a_contract_and_the_pdf_is_kept_byte_for_byte(): void
    {
        $pdf = ImportScenario::pdf('original')."<< /Type /Sig /ByteRange [0 1 2 3] >>\n";
        $documents = Document::query()->count();

        $response = $this->import(ImportScenario::body('A-1', ['contract_reference' => 'SYN-1'], $pdf))
            ->assertCreated()
            ->assertJsonPath('outcome', 'created')
            ->assertJsonPath('contract.title', 'Synthetic imported services agreement')
            ->assertJsonPath('contract.reference', 'SYN-1')
            ->assertJsonPath('contract.counterparties.0.email', 'avery@example.test')
            ->assertJsonPath('contract.flags', [])
            ->assertJsonPath('instrument.kind', 'original')
            ->assertJsonPath('instrument.source', 'imported')
            ->assertJsonPath('instrument.source_label', 'Imported — not executed here')
            ->assertJsonPath('instrument.envelope_id', null)
            ->assertJsonPath('instrument.executed_at', '2025-01-10T00:00:00+00:00')
            ->assertJsonPath('instrument.effective_at', '2025-02-01T00:00:00+00:00')
            ->assertJsonPath('instrument.imported_record.label', 'Imported — not executed here')
            ->assertJsonPath('instrument.imported_record.sha256', hash('sha256', $pdf))
            ->assertJsonPath('instrument.imported_record.bytes', strlen($pdf))
            ->assertJsonPath('instrument.imported_record.source.system', 'legacy-dms')
            ->assertJsonPath('instrument.imported_record.source.id', 'A-1')
            ->assertJsonPath('instrument.imported_record.verification', 'unverifiable')
            ->assertJsonPath('instrument.imported_record.embedded_signatures', 'not_validated')
            ->assertJsonPath('instrument.imported_record.file_name', 'synthetic-A-1.pdf')
            ->assertJsonPath('instrument.imported_record.imported_by.type', 'system');

        $record = ImportedRecord::query()->sole();
        $this->assertSame($pdf, Storage::disk('documents')->get($record->path));
        $this->assertSame('imported/'.$this->scenario->workspace->public_id.'/imported_pdf-'.hash('sha256', $pdf).'.pdf', $record->path);

        // Never preparation: no document row, nothing sealed, no artifact.
        $this->assertSame($documents, Document::query()->count());
        $this->assertSame(0, DB::table('artifacts')->count());

        foreach ([ContractRecorder::CONTRACT_CREATED, ContractImporter::DOCUMENT_IMPORTED, ContractRecorder::INSTRUMENT_ATTACHED] as $action) {
            $this->assertSame(1, AuditEvent::query()->where('action', $action)->count(), $action);
        }

        $this->assertStringStartsWith(
            'integration.native credential ',
            (string) AuditEvent::query()->where('action', ContractImporter::DOCUMENT_IMPORTED)->sole()->actor_label,
        );

        // The detail reads it the same way.
        $this->getJson('/api/v1/contracts/'.$response->json('contract.id'), $this->headers([Scope::ContractsRead]))
            ->assertOk()
            ->assertJsonPath('instruments.0.source_label', 'Imported — not executed here')
            ->assertJsonPath('instruments.0.imported_record.verification', 'unverifiable');
    }

    public function test_every_kind_can_be_imported_into_a_contract_named_by_id(): void
    {
        $contractId = (string) $this->import(ImportScenario::body('K-original'))->assertCreated()->json('contract.id');
        $date = 2;

        foreach (InstrumentKind::cases() as $kind) {
            if ($kind === InstrumentKind::Original) {
                continue;
            }

            $this->import(ImportScenario::body('K-'.$kind->value, [
                'kind' => $kind->value,
                'contract_id' => $contractId,
                'restates' => $kind === InstrumentKind::Amendment,
                'executed_date' => sprintf('2025-03-%02d', $date),
                'effective_date' => sprintf('2025-03-%02d', $date++),
                'title' => null,
            ]))
                ->assertCreated()
                ->assertJsonPath('outcome', 'attached')
                ->assertJsonPath('instrument.kind', $kind->value)
                ->assertJsonPath('instrument.restates', $kind === InstrumentKind::Amendment)
                ->assertJsonPath('contract.id', $contractId);
        }

        $kinds = ContractInstrument::query()->orderBy('sequence')->pluck('kind')->map(static fn (InstrumentKind $kind): string => $kind->value)->all();
        $this->assertSame(array_map(static fn (InstrumentKind $kind): string => $kind->value, InstrumentKind::cases()), $kinds);
        $this->assertSame(1, Contract::query()->count());
    }

    public function test_a_contract_is_named_by_reference_and_an_unknown_or_foreign_id_is_a_404(): void
    {
        $this->import(ImportScenario::body('R-1', ['contract_reference' => 'SYN-REF']))->assertCreated();

        $this->import(ImportScenario::body('R-2', [
            'kind' => 'amendment',
            'contract_reference' => 'SYN-REF',
            'executed_date' => '2025-06-01',
            'effective_date' => '2025-06-01',
        ]))->assertCreated()->assertJsonPath('outcome', 'attached')->assertJsonPath('contract.reference', 'SYN-REF');

        $foreign = ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));

        $this->import(ImportScenario::body('R-3', ['kind' => 'amendment', 'contract_id' => $foreign->public_id]))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $this->import(ImportScenario::body('R-4', ['kind' => 'amendment', 'contract_id' => '01JA0000000000000000000000']))
            ->assertNotFound();

        $this->import(ImportScenario::body('R-5', ['kind' => 'amendment', 'contract_id' => null, 'contract_reference' => null]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['contract_id']]]]);

        $this->assertSame(1, Contract::query()->where('workspace_id', $this->scenario->workspace->getKey())->count());
        $this->assertSame(2, ImportedRecord::query()->count());
    }

    public function test_an_import_can_attach_to_a_contract_signed_here(): void
    {
        $contract = ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));

        $this->import(ImportScenario::body('S-1', [
            'kind' => 'renewal',
            'contract_id' => $contract->public_id,
            'executed_date' => '2027-01-01',
            'effective_date' => '2027-01-01',
        ]))
            ->assertCreated()
            ->assertJsonPath('contract.instruments.0.source', 'envelope')
            ->assertJsonPath('contract.instruments.0.source_label', 'Signed here')
            ->assertJsonPath('contract.instruments.1.source', 'imported')
            ->assertJsonPath('contract.flags', []);

        $this->import(ImportScenario::body('S-2', ['contract_id' => $contract->public_id]))
            ->assertConflict()
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.details.reason', 'contract_has_original');
    }

    public function test_a_repeat_returns_what_the_first_import_created_and_writes_nothing(): void
    {
        $body = ImportScenario::body('I-1');
        $first = $this->import($body)->assertCreated();
        $lastAudit = (int) AuditEvent::query()->max('id');

        $this->import($body)
            ->assertOk()
            ->assertJsonPath('outcome', 'already_imported')
            ->assertJsonPath('contract.id', $first->json('contract.id'))
            ->assertJsonPath('instrument.id', $first->json('instrument.id'));

        // A different note is commentary, not a different import.
        $this->import(['note' => 'Sent again'] + $body)->assertOk()->assertJsonPath('outcome', 'already_imported');

        $this->assertSame(1, Contract::query()->count());
        $this->assertSame(1, ImportedRecord::query()->count());
        $this->assertSame([], AuditEvent::query()->where('id', '>', $lastAudit)->where('action', 'like', 'contracts.%')->pluck('action')->all());
    }

    public function test_a_conflicting_repeat_is_refused_naming_what_differs(): void
    {
        $first = $this->import(ImportScenario::body('C-1'))->assertCreated();

        $this->import(ImportScenario::body('C-1', ['executed_date' => '2025-01-11']))
            ->assertConflict()
            ->assertJsonPath('error.code', 'import_conflict')
            ->assertJsonPath('error.details.differences', ['executed_date'])
            ->assertJsonPath('error.details.contract_id', $first->json('contract.id'))
            ->assertJsonPath('error.details.instrument_id', $first->json('instrument.id'));

        $this->import(ImportScenario::body('C-1', [], ImportScenario::pdf('other bytes')))
            ->assertConflict()
            ->assertJsonPath('error.details.differences', ['document_sha256']);

        // The same source id under another source system is another document.
        $this->import(ImportScenario::body('C-1', ['source_system' => 'other-dms']))->assertCreated();

        $this->assertSame(2, ImportedRecord::query()->count());
    }

    public function test_the_source_hash_is_matched_mismatched_or_unverifiable(): void
    {
        $pdf = ImportScenario::pdf('hashed');

        $this->import(ImportScenario::body('H-1', ['source_hash' => strtoupper(hash('sha256', $pdf)), 'source_hash_algorithm' => 'sha256'], $pdf))
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.verification', 'matched')
            ->assertJsonPath('instrument.imported_record.source.hash', hash('sha256', $pdf));

        $this->import(ImportScenario::body('H-2', ['source_hash' => hash('sha512', $pdf), 'source_hash_algorithm' => 'sha512'], $pdf))
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.verification', 'matched');

        $this->import(ImportScenario::body('H-3', ['source_hash' => hash('md5', 'something else'), 'source_hash_algorithm' => 'md5'], $pdf))
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.verification', 'mismatched')
            ->assertJsonPath('instrument.imported_record.sha256', hash('sha256', $pdf));

        $this->import(ImportScenario::body('H-4', [], $pdf))
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.verification', 'unverifiable')
            ->assertJsonPath('instrument.imported_record.source.hash', null);

        $this->import(ImportScenario::body('H-5', ['source_hash' => 'abc123', 'source_hash_algorithm' => 'sha256'], $pdf))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['source_hash']]]]);

        $this->import(ImportScenario::body('H-6', ['source_hash' => hash('sha256', $pdf), 'source_hash_algorithm' => 'crc32'], $pdf))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['source_hash_algorithm']]]]);

        $this->import(ImportScenario::body('H-7', ['source_hash' => hash('sha256', $pdf)], $pdf))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['source_hash_algorithm']]]]);
    }

    public function test_a_missing_original_is_flagged_and_cleared_when_one_arrives_first_in_the_history(): void
    {
        $amendment = $this->import(ImportScenario::body('F-amend', [
            'kind' => 'amendment',
            'contract_reference' => 'SYN-FLAG',
            'executed_date' => '2025-06-01',
            'effective_date' => '2025-07-01',
        ]))
            ->assertCreated()
            ->assertJsonPath('outcome', 'created')
            ->assertJsonPath('contract.flags.0.flag', 'original_not_on_file');

        $this->assertStringContainsString('amendment (#1)', (string) $amendment->json('contract.flags.0.reason'));

        $original = $this->import(ImportScenario::body('F-original', ['contract_reference' => 'SYN-FLAG']))
            ->assertCreated()
            ->assertJsonPath('outcome', 'attached')
            ->assertJsonPath('contract.flags', []);

        // Executed before the amendment, so it goes first and the amendment moves up.
        $original->assertJsonPath('contract.instruments.0.kind', 'original')
            ->assertJsonPath('contract.instruments.0.sequence', 1)
            ->assertJsonPath('contract.instruments.1.kind', 'amendment')
            ->assertJsonPath('contract.instruments.1.sequence', 2);

        $flagEvents = AuditEvent::query()->where('action', HistoryFlags::FLAGS_CHANGED)->orderBy('id')->get();
        $this->assertCount(2, $flagEvents);
        $this->assertSame(['original_not_on_file'], $flagEvents[0]->payload['raised']);
        $this->assertSame(['original_not_on_file'], $flagEvents[1]->payload['cleared']);

        $renumbering = AuditEvent::query()->where('action', ContractRecorder::INSTRUMENT_ATTACHED)->orderByDesc('id')->firstOrFail();
        $this->assertEquals([$amendment->json('instrument.id') => ['from' => 1, 'to' => 2]], $renumbering->payload['renumbered']);
    }

    public function test_impossible_orderings_raise_history_needs_review_with_the_reason(): void
    {
        $contractId = (string) $this->import(ImportScenario::body('O-original'))->assertCreated()->json('contract.id');

        $this->import(ImportScenario::body('O-termination', [
            'kind' => 'termination',
            'contract_id' => $contractId,
            'executed_date' => '2025-05-01',
            'effective_date' => '2025-05-01',
            'terms' => ['termination_effective_date' => '2025-06-30'],
        ]))->assertCreated()->assertJsonPath('contract.flags', [])->assertJsonPath('contract.status', 'terminated');

        $late = $this->import(ImportScenario::body('O-amendment', [
            'kind' => 'amendment',
            'contract_id' => $contractId,
            'executed_date' => '2025-07-01',
            'effective_date' => '2025-07-15',
        ]))->assertCreated()->assertJsonPath('contract.flags.0.flag', 'history_needs_review');

        $this->assertSame(
            'The amendment (#3) takes effect on 2025-07-15, after the termination (#2) took effect on 2025-06-30.',
            $late->json('contract.flags.0.reason'),
        );

        $early = $this->import(ImportScenario::body('O-renewal', [
            'kind' => 'renewal',
            'contract_id' => $contractId,
            'executed_date' => '2025-01-11',
            'effective_date' => '2025-01-20',
        ]))->assertCreated();

        $this->assertStringContainsString(
            'The renewal (#2) takes effect on 2025-01-20, before the original (#1) did on 2025-02-01.',
            (string) $early->json('contract.flags.0.reason'),
        );
        $this->assertStringContainsString('after the termination', (string) $early->json('contract.flags.0.reason'));
    }

    public function test_terms_are_recorded_through_the_terms_recorder_and_bad_terms_write_nothing(): void
    {
        $this->import(ImportScenario::body('T-1', [
            'terms' => ['effective_date' => '2025-02-01', 'term_end' => '2026-01-31', 'auto_renew' => false],
            'note' => 'Combined scan: original and two amendments in one PDF',
        ]))
            ->assertCreated()
            ->assertJsonPath('contract.status', 'expired')
            ->assertJsonPath('contract.terms.term_end.value', '2026-01-31')
            ->assertJsonPath('contract.term_history.0.note', 'Combined scan: original and two amendments in one PDF')
            ->assertJsonPath('instrument.imported_record.note', 'Combined scan: original and two amendments in one PDF');

        $this->assertSame(3, ContractTerm::query()->count());

        $this->import(ImportScenario::body('T-2', ['terms' => ['term_end' => '2024-01-31', 'effective_date' => '2025-02-01']]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['terms.term_end']]]]);

        $this->import(ImportScenario::body('T-3', ['terms' => ['termination_effective_date' => '2025-12-31']]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['terms.termination_effective_date']]]]);

        $this->assertSame(1, Contract::query()->count());
        $this->assertSame(1, ImportedRecord::query()->count());
    }

    public function test_the_request_is_refused_field_by_field(): void
    {
        $this->import(ImportScenario::body('V-1', ['title' => null]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['title']]]]);

        $this->import(ImportScenario::body('V-2', ['kind' => 'renewal', 'restates' => true, 'contract_reference' => 'X']))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['restates']]]]);

        $this->import(ImportScenario::body('V-3', ['kind' => 'signed', 'executed_date' => '10/01/2025']))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['kind']]]]);

        $this->import(ImportScenario::body('V-4', ['document' => base64_encode('{"not": "a pdf"}')]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['document']]]]);

        $this->import(ImportScenario::body('V-5', ['document' => null]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['document']]]]);

        $this->assertSame(0, ImportedRecord::query()->count());
    }

    public function test_importing_needs_contracts_write_and_reading_the_document_needs_contracts_read(): void
    {
        $pdf = ImportScenario::pdf('scoped');

        $this->postJson('/api/v1/contracts/import', ImportScenario::body('P-1', [], $pdf), $this->headers([Scope::ContractsRead]))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');

        $created = $this->import(ImportScenario::body('P-1', [], $pdf))->assertCreated();
        $url = '/api/v1/contracts/'.$created->json('contract.id').'/instruments/'.$created->json('instrument.id').'/document';

        $this->get($url, $this->headers([Scope::ContractsWrite]))->assertForbidden();

        $download = $this->get($url, $this->headers([Scope::ContractsRead]))->assertOk();
        $this->assertSame($pdf, $download->streamedContent());
        $this->assertSame('application/pdf', $download->headers->get('Content-Type'));
        $this->assertSame(hash('sha256', $pdf), $download->headers->get('X-Document-Sha256'));
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        $signedHere = ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));
        $this->get('/api/v1/contracts/'.$signedHere->public_id.'/instruments/'.$signedHere->instruments()->sole()->public_id.'/document', $this->headers([Scope::ContractsRead]))
            ->assertNotFound();

        $theirs = NativeApiScenario::create();
        $this->get($url, NativeApiScenario::headers($theirs->credential([Scope::ContractsRead])))->assertNotFound();
    }

    public function test_a_large_document_is_uploaded_first_and_named_by_document_id(): void
    {
        $pdf = ImportScenario::pdf('uploaded');

        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'synthetic-large.pdf', 'file_size' => strlen($pdf)], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->assertJsonStructure(['document_id', 'upload_url', 'expires_in', 'max_bytes']);

        $documentId = (string) $issued->json('document_id');
        $url = (string) $issued->json('upload_url');

        $this->call('PUT', $url.'x', [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');

        $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)
            ->assertOk()
            ->assertJsonPath('document_id', $documentId)
            ->assertJsonPath('sha256', hash('sha256', $pdf))
            ->assertJsonPath('bytes', strlen($pdf));

        $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)
            ->assertConflict()
            ->assertJsonPath('error.details.reason', 'upload_state');

        $body = ['document_id' => $documentId] + array_diff_key(ImportScenario::body('U-1'), ['document' => true, 'file_name' => true]);

        $this->import($body)
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.sha256', hash('sha256', $pdf))
            ->assertJsonPath('instrument.imported_record.file_name', 'synthetic-large.pdf');

        $this->assertNotNull(ContractImportUpload::query()->sole()->consumed_at);
        $this->assertSame($documentId, ImportedRecord::query()->sole()->upload_id);

        // The same request again is a repeat; using the upload for another source is not possible.
        $this->import($body)->assertOk()->assertJsonPath('outcome', 'already_imported');
        $this->import(['source_id' => 'U-2'] + $body)->assertNotFound()->assertJsonPath('error.details.reason', 'not_found');
    }

    public function test_an_upload_refuses_what_is_not_a_pdf_too_large_or_expired(): void
    {
        $headers = $this->headers([Scope::ContractsWrite]);

        $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'x.pdf', 'file_size' => 60_000_000], $headers)
            ->assertUnprocessable();

        $url = (string) $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'x.pdf', 'file_size' => 20], $headers)->json('upload_url');

        $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/pdf'], str_repeat('A', 40))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['file_size']]]]);

        $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/pdf'], 'GIF89a not a pdf')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['document']]]]);

        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'late.pdf', 'file_size' => 200], $headers);
        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], ImportScenario::pdf('late'))->assertOk();
        $this->travel(25)->hours();

        $this->import(['document_id' => $issued->json('document_id')] + array_diff_key(ImportScenario::body('E-1'), ['document' => true]))
            ->assertNotFound();
    }

    /**
     * An import finds the upload usable, then waits (on a contract lock) past its expiry. Once
     * expired, retention no longer counts the upload as holding its object, so the claim itself
     * must refuse rather than record an import of bytes that may be gone.
     */
    public function test_an_upload_that_expires_while_its_import_waits_cannot_be_claimed(): void
    {
        $headers = $this->headers([Scope::ContractsWrite]);
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'slow.pdf', 'file_size' => 200], $headers);
        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], ImportScenario::pdf('slow'))->assertOk();
        $upload = ContractImportUpload::query()->where('public_id', $issued->json('document_id'))->sole();

        $this->travel(25)->hours();

        try {
            app(ImportedDocuments::class)->consume($upload);
            $this->fail('An expired upload must not be claimed.');
        } catch (ImportRefused $refused) {
            $this->assertStringContainsString((string) $issued->json('document_id'), $refused->getMessage());
        }

        $this->assertNull($upload->refresh()->consumed_at);
    }

    public function test_only_a_file_that_starts_as_a_pdf_is_kept_inline_or_uploaded(): void
    {
        $disguised = "<html><body>\n%PDF-1.7 not really a PDF</body></html>\n";

        $this->import(ImportScenario::body('MIME-1', ['document' => base64_encode($disguised)]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['document']]]]);

        $url = (string) $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'x.pdf', 'file_size' => strlen($disguised)], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->json('upload_url');

        $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $disguised)
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['document']]]]);

        $this->assertSame(0, ImportedRecord::query()->count());
        $this->assertNull(ContractImportUpload::query()->sole()->sha256);
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_an_upload_whose_stored_bytes_are_gone_or_changed_is_refused_and_nothing_is_written(): void
    {
        foreach (['gone' => null, 'changed' => ImportScenario::pdf('something else')] as $case => $replacement) {
            $pdf = ImportScenario::pdf('vanishing '.$case);
            $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'v.pdf', 'file_size' => strlen($pdf)], $this->headers([Scope::ContractsWrite]));
            $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

            $upload = ContractImportUpload::query()->where('public_id', $issued->json('document_id'))->sole();
            $replacement === null
                ? Storage::disk('documents')->delete((string) $upload->path)
                : Storage::disk('documents')->put((string) $upload->path, $replacement);

            $this->import(['document_id' => $issued->json('document_id')] + array_diff_key(ImportScenario::body('GONE-'.$case), ['document' => true]))
                ->assertConflict()
                ->assertJsonPath('error.details.reason', 'upload_state')
                ->assertJsonPath('error.details.document_id', $issued->json('document_id'));

            $this->assertNull($upload->refresh()->consumed_at, $case);
        }

        $this->assertSame(0, ImportedRecord::query()->count());
        $this->assertSame(0, Contract::query()->count());
    }

    public function test_an_identical_original_racing_into_a_contract_without_one_is_a_repeat(): void
    {
        $this->import(ImportScenario::body('RACE-amend', [
            'kind' => 'amendment',
            'contract_reference' => 'SYN-RACE',
            'executed_date' => '2025-06-01',
            'effective_date' => '2025-06-01',
        ]))->assertCreated();

        $body = ImportScenario::body('RACE-original', ['contract_reference' => 'SYN-RACE']);
        $importer = app(ContractImporter::class);
        $request = ImportRequestParser::parse($body);
        $actor = AuditActor::system('tests');
        $workspace = $this->scenario->workspace;
        $first = null;

        // The first import commits between the second one's look-up of the source and the locked
        // section: the second sees nothing at first, then finds the contract has an original.
        DB::listen(function (QueryExecuted $query) use (&$first, $importer, $request, $workspace, $actor): void {
            if ($first === null && str_contains($query->sql, 'contract_imported_records') && str_starts_with(strtolower($query->sql), 'select')) {
                $first = false;
                $first = $importer->import($workspace, $request, $actor);
            }
        });

        $second = $importer->import($workspace, $request, $actor);

        $this->assertInstanceOf(ImportOutcome::class, $first);
        $this->assertSame(ImportOutcome::ATTACHED, $first->outcome);
        $this->assertSame(ImportOutcome::ALREADY_IMPORTED, $second->outcome);
        $this->assertSame($first->instrument->public_id, $second->instrument->public_id);
        $this->assertSame(1, ImportedRecord::query()->where('source_id', 'RACE-original')->count());
    }

    public function test_an_identical_upload_first_retry_racing_the_first_is_a_repeat(): void
    {
        $pdf = ImportScenario::pdf('racing upload');
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'race.pdf', 'file_size' => strlen($pdf)], $this->headers([Scope::ContractsWrite]));
        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

        $body = ['document_id' => $issued->json('document_id')] + array_diff_key(ImportScenario::body('RACE-upload'), ['document' => true]);
        $importer = app(ContractImporter::class);
        $request = ImportRequestParser::parse($body);
        $actor = AuditActor::system('tests');
        $workspace = $this->scenario->workspace;
        $first = null;

        // The first import commits after the second has found the upload usable and before it
        // claims it: the second starts its own contract, then cannot have the upload.
        DB::listen(function (QueryExecuted $query) use (&$first, $importer, $request, $workspace, $actor): void {
            if ($first === null && str_contains($query->sql, 'contract_import_uploads') && str_starts_with(strtolower($query->sql), 'select')) {
                $first = false;
                $first = $importer->import($workspace, $request, $actor);
            }
        });

        $second = $importer->import($workspace, $request, $actor);

        $this->assertInstanceOf(ImportOutcome::class, $first);
        $this->assertSame(ImportOutcome::CREATED, $first->outcome);
        $this->assertSame(ImportOutcome::ALREADY_IMPORTED, $second->outcome);
        $this->assertSame($first->contract->public_id, $second->contract->public_id);
        $this->assertSame(1, Contract::query()->count(), 'The losing attempt\'s contract was rolled back.');
        $this->assertSame(1, ImportedRecord::query()->count());
    }

    public function test_source_ids_that_differ_only_by_case_are_different_documents(): void
    {
        $this->import(ImportScenario::body('Doc-AbC'))->assertCreated();
        $this->import(ImportScenario::body('doc-abc'))->assertCreated()->assertJsonPath('outcome', 'created');
        $this->import(ImportScenario::body('DOC-ABC', ['source_system' => 'LEGACY-DMS']))->assertCreated();

        // Each is still its own repeat.
        $this->import(ImportScenario::body('doc-abc'))->assertOk()->assertJsonPath('outcome', 'already_imported');

        $this->assertSame(
            ['DOC-ABC', 'Doc-AbC', 'doc-abc'],
            ImportedRecord::query()->orderBy('source_id')->pluck('source_id')->sort()->values()->all(),
        );

        // On MySQL and MariaDB the default collation folds case; the key columns are binary.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['source_system', 'source_id'] as $column) {
                $collation = DB::selectOne(
                    'select COLLATION_NAME as collation_name from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?',
                    ['contract_imported_records', $column],
                );
                $this->assertSame('utf8mb4_bin', $collation?->collation_name, $column);
            }
        }
    }

    public function test_no_temporary_copy_is_left_behind_after_checking_a_non_sha256_source_hash(): void
    {
        $pdf = ImportScenario::pdf('digested with sha1 and md5');
        $before = $this->temporaryCopies();

        $this->import(ImportScenario::body('TMP-sha1', ['source_hash' => hash('sha1', $pdf), 'source_hash_algorithm' => 'sha1'], $pdf))
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.verification', 'matched');
        $this->import(ImportScenario::body('TMP-md5', ['source_hash' => hash('md5', 'other'), 'source_hash_algorithm' => 'md5'], $pdf))
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.verification', 'mismatched');

        $this->assertSame($before, $this->temporaryCopies());
    }

    public function test_a_second_import_of_the_same_pdf_reuses_its_object_and_never_rewrites_it(): void
    {
        $pdf = ImportScenario::pdf('shared by two source ids');
        $this->import(ImportScenario::body('SHARED-1', [], $pdf))->assertCreated();
        $path = ImportedRecord::query()->sole()->path;

        // From here every write tears: half the bytes land where they were sent, then it fails.
        $this->app->instance(ArtifactStore::class, $this->tearingStore());

        $second = app(ContractImporter::class)->import(
            $this->scenario->workspace,
            ImportRequestParser::parse(ImportScenario::body('SHARED-2', [], $pdf)),
            AuditActor::system('tests'),
        );

        $this->assertSame(ImportOutcome::CREATED, $second->outcome);

        $this->assertSame($pdf, Storage::disk('documents')->get($path), 'The first agreement\'s PDF is intact.');
        $this->assertSame([$path, $path], ImportedRecord::query()->orderBy('id')->pluck('path')->all());
        $this->assertSame([$path], Storage::disk('documents')->allFiles());
    }

    public function test_a_new_pdf_is_never_visible_under_its_key_half_written(): void
    {
        $this->app->instance(ArtifactStore::class, $this->tearingStore());
        $pdf = ImportScenario::pdf('torn on the way in');

        try {
            app(ImportedDocuments::class)->store($this->scenario->workspace, $pdf);
            $this->fail('A torn write was reported as stored.');
        } catch (ArtifactStorageException) {
            // Expected.
        }

        $this->assertSame([], Storage::disk('documents')->allFiles(), 'Neither the key nor a staging copy is left.');

        // A store that works publishes it under its key and leaves nothing beside it.
        $this->app->forgetInstance(ArtifactStore::class);
        $stored = app(ImportedDocuments::class)->store($this->scenario->workspace, $pdf);

        $this->assertSame([$stored->path], Storage::disk('documents')->allFiles());
        $this->assertSame($pdf, Storage::disk('documents')->get($stored->path));
    }

    public function test_an_imported_pdf_is_published_through_a_staging_key_on_an_object_store_too(): void
    {
        InMemoryObjectStore::register();
        Storage::forgetDisk('documents');
        config(['filesystems.disks.documents' => InMemoryObjectStore::disk('esign-import-publish')]);

        try {
            $pdf = ImportScenario::pdf('on an object store');
            $documents = app(ImportedDocuments::class);
            $stored = $documents->store($this->scenario->workspace, $pdf);
            $again = $documents->store($this->scenario->workspace, $pdf);

            $this->assertSame($stored->path, $again->path);
            $this->assertSame([$stored->path], InMemoryObjectStore::keys('esign-import-publish'));
            $this->assertSame($pdf, Storage::disk('documents')->get($stored->path));
        } finally {
            InMemoryObjectStore::forget();
        }
    }

    public function test_a_stored_object_that_no_longer_matches_its_digest_is_refused_and_left_alone(): void
    {
        Log::spy();
        $pdf = ImportScenario::pdf('damaged in storage');
        $path = 'imported/'.$this->scenario->workspace->public_id.'/imported_pdf-'.hash('sha256', $pdf).'.pdf';
        $damaged = substr($pdf, 0, 20);
        Storage::disk('documents')->put($path, $damaged);

        $this->import(ImportScenario::body('DAMAGED-1', [], $pdf))
            ->assertConflict()
            ->assertJsonPath('error.details.reason', 'stored_document_mismatch');

        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'd.pdf', 'file_size' => strlen($pdf)], $this->headers([Scope::ContractsWrite]));
        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)
            ->assertConflict()
            ->assertJsonPath('error.details.reason', 'stored_document_mismatch');

        $this->assertSame($damaged, Storage::disk('documents')->get($path), 'The object is not overwritten.');
        $this->assertSame([$path], Storage::disk('documents')->allFiles());
        $this->assertSame(0, ImportedRecord::query()->count());
        $this->assertNull(ContractImportUpload::query()->sole()->uploaded_at, 'The upload can be retried once an operator restores the object.');
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'no longer matches') && ($context['path'] ?? null) === $path)
            ->twice();
    }

    public function test_an_instrument_has_exactly_one_source(): void
    {
        $this->import(ImportScenario::body('INV-1'))->assertCreated();
        $instrument = ContractInstrument::query()->sole();
        $envelope = ContractScenario::completed($this->scenario->signing);

        $instrument->envelope_id = $envelope->getKey();

        try {
            $instrument->save();
            $this->fail('An instrument was saved with two sources.');
        } catch (\LogicException) {
            $this->assertNull($instrument->refresh()->envelope_id);
        }

        $instrument->imported_record_id = null;
        $this->expectException(\LogicException::class);
        $instrument->save();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function import(array $body): TestResponse
    {
        return $this->postJson('/api/v1/contracts/import', $body, $this->headers([Scope::ContractsWrite, Scope::ContractsRead]));
    }

    /**
     * @param  list<Scope>  $scopes
     * @return array<string, string>
     */
    private function headers(array $scopes): array
    {
        return NativeApiScenario::headers($this->scenario->credential($scopes));
    }

    /**
     * An {@see ArtifactStore} whose every write tears, as an interrupted write to a local disk
     * does: half the bytes land at the key it was given, then it fails.
     */
    private function tearingStore(): ArtifactStore
    {
        $inner = app(ArtifactStore::class);

        return new class($inner) implements ArtifactStore
        {
            public function __construct(private readonly ArtifactStore $inner) {}

            public function putVerified(string $disk, ArtifactStorageKey $key, string $bytes, string $sha256): void
            {
                Storage::disk($disk)->put($key->value, substr($bytes, 0, intdiv(strlen($bytes), 2)));

                throw new ArtifactStorageException("Storing artifact {$key->value} was interrupted.");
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
        };
    }

    /**
     * @return list<string>
     */
    private function temporaryCopies(): array
    {
        $found = glob(sys_get_temp_dir().'/esign-import-*') ?: [];
        sort($found);

        return $found;
    }
}

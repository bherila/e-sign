<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\EvidenceDocument;
use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Evidence\Finalization\FinalizationInput;
use App\Domain\Signing\Envelopes\AttestationDigest;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\RecipientAttestation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\FinalizationScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;
use ZipArchive;

/**
 * An evidence export can be checked without the service: `scripts/verify-evidence.php`
 * recomputes every digest whose inputs the export carries, and says which ones need records
 * only the service holds.
 *
 * The script is run as a separate `php` process against a bundle the real exporter wrote, so
 * what is pinned is the thing a reader actually does — and the app and the script are held to
 * the same digests, which is the proof that the script's port of the canonical encoding is
 * faithful.
 */
class OfflineEvidenceVerifierTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            is_dir($path) ? File::deleteDirectory($path) : @unlink($path);
        }

        parent::tearDown();
    }

    public function test_a_new_acceptance_is_v2_and_its_digest_recomputes_from_the_export_alone(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        $report = $this->verify($this->bundle($envelope));

        $this->assertSame(0, $report['exit'], $report['output']);
        $this->assertSame(0, $report['summary']['FAIL']);

        $attestations = RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->orderBy('id')->get();
        $this->assertCount(2, $attestations);

        foreach ($attestations as $attestation) {
            $this->assertSame(AttestationDigest::ENCODING_V2, $attestation->encoding);
            $this->assertTrue(AttestationDigest::verifies($attestation));

            // The script, from the export alone, arrives at the digest the application wrote.
            $result = $report['by_check']['attestation_sha256:'.$attestation->public_id];
            $this->assertSame('PASS', $result['status'], $result['detail']);
            $this->assertSame($attestation->attestation_sha256, $result['computed']);
            $this->assertSame('PASS', $report['by_check']['attestation_link:'.$attestation->public_id]['status']);
            $this->assertSame('PASS', $report['by_check']['attestation_binds:'.$attestation->public_id]['status']);
        }

        // Every digest an acceptance binds is recomputed from files and canonical JSON in the export.
        $this->assertSame($envelope->document_sha256, $report['by_check']['document_sha256']['computed']);
        $this->assertSame($envelope->field_schema_sha256, $report['by_check']['field_schema_sha256']['computed']);
        $this->assertSame($attestations[0]->material_values_sha256, $report['by_check']['material_values_sha256']['computed']);
        $this->assertSame('PASS', $report['by_check']['digest_index']['status']);
        $this->assertSame('PASS', $report['by_check']['seal-certificate']['status']);
        $this->assertSame('PASS', $report['by_check']['artifact:executed_pdf']['status']);

        // What it cannot recompute is exactly what the evidence says needs privileged records:
        // signer-specific values (a signature image is not exported as data), and the seal binding.
        $evidence = $this->evidence($envelope);
        $privileged = array_column($evidence['verification']['not_recomputable'], 'name');
        $notRecomputable = array_keys(array_filter(
            $report['by_check'],
            static fn (array $result): bool => $result['status'] === 'NOT-RECOMPUTABLE',
        ));

        $this->assertNotEmpty($privileged);
        foreach ($privileged as $name) {
            $this->assertStringStartsWith('field_value_sha256:', $name);
        }
        sort($privileged);
        $this->assertSame([...$privileged, 'seal-binding'], $notRecomputable);

        // And at least one material value's own digest recomputes from the exported values.
        $this->assertNotEmpty(array_filter(
            $report['by_check'],
            static fn (array $result, string $check): bool => str_starts_with($check, 'field_value_sha256:') && $result['status'] === 'PASS',
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    public function test_an_existing_v1_attestation_still_verifies_in_app_and_is_marked_not_recomputable_in_the_export(): void
    {
        $scenario = $this->withLegacyFirstAcceptance();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        [$legacy, $current] = RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->orderBy('id')->get()->all();

        // In the application: each row verifies under the encoding it was written with.
        $this->assertNull($legacy->encoding);
        $this->assertSame(AttestationDigest::ENCODING_V1, AttestationDigest::encodingOf($legacy));
        $this->assertTrue(AttestationDigest::verifies($legacy));
        $this->assertTrue(AttestationDigest::verifies($current));

        // In the export: the v1 entry says it cannot be recomputed, and from what.
        $chain = $this->evidence($envelope)['attestation_chain'];
        $this->assertSame(AttestationDigest::ENCODING_V1, $chain[0]['encoding']);
        $this->assertFalse($chain[0]['recomputable']);
        $this->assertSame(['session_ref', 'client_evidence'], $chain[0]['privileged_inputs']);
        $this->assertArrayNotHasKey('client_evidence_sha256', $chain[0]);
        $this->assertArrayNotHasKey('session_ref', $chain[0]);

        $index = collect($this->evidence($envelope)['digest_index'])->keyBy('name');
        $this->assertFalse($index['attestation_sha256:'.$legacy->public_id]['recomputable']);
        $this->assertTrue($index['attestation_sha256:'.$current->public_id]['recomputable']);
        $this->assertContains(
            'attestation_sha256:'.$legacy->public_id,
            array_column($this->evidence($envelope)['verification']['not_recomputable'], 'name'),
        );

        // The verifier reports it as not recomputable, with the reason, and that is not a failure.
        $report = $this->verify($this->bundle($envelope));
        $this->assertSame(0, $report['exit'], $report['output']);
        $result = $report['by_check']['attestation_sha256:'.$legacy->public_id];
        $this->assertSame('NOT-RECOMPUTABLE', $result['status']);
        $this->assertStringContainsString('session_ref, client_evidence', $result['detail']);

        // A v1 row keeps its pre-v2 shape in the finalization snapshot, so an all-v1 envelope's
        // snapshot digest is what it was before v2 existed.
        $input = FinalizationInput::capture($envelope);
        $this->assertArrayNotHasKey('encoding', $input->attestations[0]);
        $this->assertArrayNotHasKey('client_evidence_sha256', $input->attestations[0]);
        $this->assertSame(AttestationDigest::ENCODING_V2, $input->attestations[1]['encoding']);
    }

    public function test_a_chain_that_spans_v1_and_v2_links_and_the_v2_link_recomputes(): void
    {
        $scenario = $this->withLegacyFirstAcceptance();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        [$legacy, $current] = RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->orderBy('id')->get()->all();

        // The v2 acceptance chains onto the v1 digest, whichever encoding produced it.
        $this->assertSame($legacy->attestation_sha256, $current->prev_attestation_sha256);

        $report = $this->verify($this->bundle($envelope));

        $this->assertSame(0, $report['exit'], $report['output']);
        $this->assertSame('PASS', $report['by_check']['attestation_link:'.$legacy->public_id]['status']);
        $this->assertSame('PASS', $report['by_check']['attestation_link:'.$current->public_id]['status']);
        $this->assertSame('PASS', $report['by_check']['attestation_sha256:'.$current->public_id]['status']);
        $this->assertSame($current->attestation_sha256, $report['by_check']['attestation_sha256:'.$current->public_id]['computed']);
    }

    public function test_tampering_with_one_exported_field_makes_the_verifier_fail(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();
        $second = RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->orderByDesc('id')->firstOrFail();

        $directory = $this->extract($this->bundle($envelope));

        // Move the second acceptance by one hour, and re-list evidence.json in the manifest so
        // the member digests all still match: only the recomputed attestation digest can notice.
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($second->public_id, $evidence['attestation_chain'][1]['attestation']);
        $evidence['attestation_chain'][1]['accepted_at'] = $second->accepted_at->utc()->addHour()->format(AttestationDigest::TIME_FORMAT);
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $report = $this->verify($directory);

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('PASS', $report['by_check']['file:evidence.json']['status']);
        $this->assertSame('FAIL', $report['by_check']['attestation_sha256:'.$second->public_id]['status']);
        $this->assertSame(1, $report['summary']['FAIL'], $report['output']);
    }

    public function test_tampering_with_the_exported_material_values_or_a_member_file_makes_the_verifier_fail(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        $directory = $this->extract($this->bundle($envelope));
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $material = json_decode($evidence['material_values']['canonical_json'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($material['values']);

        // One material value changed in the exported canonical JSON.
        $material['values'][0]['value'] = 'Synthetic altered term';
        $evidence['material_values']['canonical_json'] = json_encode($material, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $report = $this->verify($directory);
        $this->assertSame(2, $report['exit']);
        $this->assertSame('FAIL', $report['by_check']['material_values_sha256']['status']);
        $this->assertSame('FAIL', $report['by_check']['field_value_sha256:'.$material['values'][0]['field']]['status']);

        // One byte of a member file changed, the manifest left alone.
        $directory = $this->extract($this->bundle($envelope));
        $handle = fopen($directory.'/reviewed-revision.pdf', 'ab');
        fwrite($handle, "\n");
        fclose($handle);

        $report = $this->verify($directory);
        $this->assertSame(2, $report['exit']);
        $this->assertSame('FAIL', $report['by_check']['file:reviewed-revision.pdf']['status']);
        $this->assertSame('FAIL', $report['by_check']['document_sha256']['status']);
    }

    public function test_an_acceptance_that_binds_other_digests_fails_even_where_their_inputs_are_not_exported(): void
    {
        $scenario = $this->withLegacyFirstAcceptance();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();
        $legacy = RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->orderBy('id')->firstOrFail();

        $directory = $this->extract($this->bundle($envelope));

        // As an export without the canonical schema and material values, and without the
        // reviewed revision: nothing at the top can be recomputed, only read. The v1 acceptance
        // then names a schema, material values and document other than the ones recorded at the
        // top. Its own digest cannot be recomputed, so only the binding check can notice.
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($legacy->public_id, $evidence['attestation_chain'][0]['attestation']);
        $evidence['field_schema']['canonical_json'] = null;
        $evidence['material_values']['canonical_json'] = null;
        $evidence['attestation_chain'][0]['field_schema_sha256'] = hash('sha256', 'another schema');
        $evidence['attestation_chain'][0]['material_values_sha256'] = hash('sha256', 'other values');
        $evidence['attestation_chain'][0]['document_sha256'] = hash('sha256', 'another document');
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->remove($directory, 'reviewed-revision.pdf');

        $report = $this->verify($directory);

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('NOT-RECOMPUTABLE', $report['by_check']['field_schema_sha256']['status']);
        $this->assertSame('NOT-RECOMPUTABLE', $report['by_check']['document_sha256']['status']);
        $binds = $report['by_check']['attestation_binds:'.$legacy->public_id];
        $this->assertSame('FAIL', $binds['status'], $report['output']);
        $this->assertStringContainsString('document_sha256', $binds['detail']);
        $this->assertStringContainsString('field_schema_sha256', $binds['detail']);
        $this->assertStringContainsString('material_values_sha256', $binds['detail']);
    }

    public function test_an_altered_v2_row_no_longer_verifies_in_app(): void
    {
        $scenario = SigningScenario::create();
        $envelope = $scenario->sent();
        $attestation = $scenario->signAs($envelope, $scenario->recipient($envelope, 'buyer'))->attestation;

        $this->assertTrue(AttestationDigest::verifies($attestation->refresh()));

        // The stored evidence changed behind the digest: the recomputed client-evidence digest
        // no longer matches what the row bound.
        DB::table('recipient_attestations')->where('id', $attestation->getKey())->update([
            'client_evidence' => json_encode(['ip' => '192.0.2.200', 'channel' => 'synthetic']),
        ]);

        $this->assertFalse(AttestationDigest::verifies($attestation->refresh()));
    }

    public function test_the_evidence_document_is_versioned_and_states_what_needs_privileged_records(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $evidence = $this->evidence($scenario->envelope->refresh());

        $this->assertSame(EvidenceDocument::VERSION, $evidence['evidence_version']);
        $this->assertSame('esign.evidence.v2', $evidence['encoding']);
        $this->assertSame(EvidenceDocument::VERIFICATION_ENCODING, $evidence['verification']['encoding']);
        $this->assertSame(
            AttestationDigest::V2_INPUTS,
            $evidence['verification']['attestation_encodings'][AttestationDigest::ENCODING_V2]['inputs'],
        );

        // Every index entry says whether it is recomputable, and a non-recomputable one says from what.
        foreach ($evidence['digest_index'] as $entry) {
            $this->assertIsBool($entry['recomputable'], $entry['name']);

            if (! $entry['recomputable']) {
                $this->assertNotEmpty($entry['privileged_inputs'], $entry['name']);
            }
        }

        // The canonical JSON is the exact preimage of the digests it sits beside.
        $this->assertSame($evidence['field_schema']['sha256'], hash('sha256', $evidence['field_schema']['canonical_json']));
        $this->assertSame($evidence['material_values']['sha256'], hash('sha256', $evidence['material_values']['canonical_json']));

        // No raw session reference or client evidence anywhere in it: digests only.
        $raw = (string) json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('session-buyer', $raw);
        $this->assertStringNotContainsString('198.51.100.7', $raw);
        $this->assertStringNotContainsString('SyntheticBrowser', $raw);
        foreach ($evidence['attestation_chain'] as $entry) {
            $this->assertArrayNotHasKey('client_evidence', $entry);
            $this->assertArrayNotHasKey('session_ref', $entry);
        }
        $this->assertStringContainsString('not an independent witness', $raw);
    }

    // ---------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------

    /**
     * Buyer then seller, with the buyer's acceptance put back exactly as the previous release
     * wrote it: esign.attestation.v1, no encoding, no client-evidence digest. The seller's v2
     * acceptance then chains onto that v1 digest.
     */
    private function withLegacyFirstAcceptance(): FinalizationScenario
    {
        return FinalizationScenario::signedWithAfterEach(static function (Envelope $envelope, SigningScenario $signing, string $signer): void {
            if ($signer !== 'buyer') {
                return;
            }

            $row = RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->sole();

            $v1 = AttestationDigest::compute(
                $envelope->public_id,
                $row->recipient()->firstOrFail()->public_id,
                $row->document_sha256,
                $row->field_schema_sha256,
                $row->material_values_sha256,
                $row->consent_policy_version,
                $row->session_ref,
                $row->accepted_at->utc()->format(AttestationDigest::TIME_FORMAT),
                $row->verification_method,
                $row->client_evidence,
                $row->prev_attestation_sha256,
            );

            DB::table('recipient_attestations')->where('id', $row->getKey())->update([
                'encoding' => null,
                'client_evidence_sha256' => null,
                'attestation_sha256' => $v1,
            ]);
        });
    }

    private function bundle(Envelope $envelope): string
    {
        $path = app(EvidenceExporter::class)->bundle($envelope);
        $this->cleanup[] = $path;

        return $path;
    }

    private function extract(string $zipPath): string
    {
        $directory = sys_get_temp_dir().'/esign-verify-'.bin2hex(random_bytes(6));
        $this->cleanup[] = $directory;

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $this->assertTrue($zip->extractTo($directory));
        $zip->close();

        return $directory;
    }

    /** Replace one member and re-list it in the manifest, so only a semantic check can notice. */
    private function rewrite(string $directory, string $member, string $contents): void
    {
        file_put_contents($directory.'/'.$member, $contents);

        $manifest = json_decode((string) file_get_contents($directory.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($manifest['files'] as $index => $entry) {
            if ($entry['file'] === $member) {
                $manifest['files'][$index]['sha256'] = hash('sha256', $contents);
                $manifest['files'][$index]['bytes'] = strlen($contents);
            }
        }

        file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Drop one member from the export and from its manifest, as an export without that file. */
    private function remove(string $directory, string $member): void
    {
        unlink($directory.'/'.$member);

        $manifest = json_decode((string) file_get_contents($directory.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'] = array_values(array_filter($manifest['files'], static fn (array $entry): bool => $entry['file'] !== $member));

        file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Run the verifier as a reader would: a separate plain `php` process.
     *
     * @return array{exit: int, output: string, summary: array<string, int>, by_check: array<string, array{status: string, check: string, detail: string, computed?: string}>}
     */
    private function verify(string $path): array
    {
        $process = new Process([PHP_BINARY, base_path('scripts/verify-evidence.php'), $path, '--json']);
        $process->run();

        $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return [
            'exit' => (int) $process->getExitCode(),
            'output' => $process->getOutput().$process->getErrorOutput(),
            'summary' => $decoded['summary'],
            'by_check' => collect($decoded['results'])->keyBy('check')->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function evidence(Envelope $envelope): array
    {
        $artifact = Artifact::query()
            ->where('envelope_id', $envelope->getKey())
            ->where('kind', ArtifactKind::EvidenceJson->value)
            ->firstOrFail();

        return json_decode(
            app(ArtifactStore::class)->get($artifact->disk, $artifact->path),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}

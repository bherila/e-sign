<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\EvidenceDocument;
use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Evidence\Finalization\EvidenceSealBinding;
use App\Domain\Evidence\Finalization\FinalizationInput;
use App\Domain\Evidence\Sealing\EvidenceBinding;
use App\Domain\Evidence\Sealing\ManifestSealer;
use App\Domain\Evidence\Sealing\SealCertificate;
use App\Domain\Signing\Envelopes\AttestationDigest;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\RecipientAttestation;
use Com\Tecnick\Pdf\Sign\Cms\Asn1;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\FinalizationScenario;
use Tests\Support\SealingFixtures;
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
        $this->assertSame('PASS', $report['by_check']['manifest-seal']['status'], $report['output']);

        // The executed PDF's seal commits to the evidence: the CMS verifies over its byte range, and
        // the digest sealed inside that range is the one the exported evidence.json reproduces.
        $evidence = $this->evidence($envelope);
        $this->assertSame('PASS', $report['by_check']['seal-binding']['status'], $report['output']);
        $this->assertSame($evidence['seal_binding']['sha256'], $report['by_check']['seal-binding']['computed']);

        // What it cannot recompute is exactly what the evidence says needs privileged records:
        // signer-specific values (a signature image is not exported as data).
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
        $this->assertSame($privileged, $notRecomputable);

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
        // the member digests all still match. Three checks notice, independently: the manifest
        // seal (the manifest was rewritten), the recomputed attestation digest, and the PDF seal
        // (the acceptance is part of the evidence bound into it).
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($second->public_id, $evidence['attestation_chain'][1]['attestation']);
        $evidence['attestation_chain'][1]['accepted_at'] = $second->accepted_at->utc()->addHour()->format(AttestationDigest::TIME_FORMAT);
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $report = $this->verify($directory);

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('PASS', $report['by_check']['file:evidence.json']['status']);
        $this->assertSame('FAIL', $report['by_check']['attestation_sha256:'.$second->public_id]['status']);
        $this->assertSame('FAIL', $report['by_check']['manifest-seal']['status']);
        $this->assertSame('FAIL', $report['by_check']['seal-binding']['status']);
        $this->assertSame(3, $report['summary']['FAIL'], $report['output']);
    }

    public function test_an_edit_to_bound_evidence_fails_the_seal_binding_even_without_a_manifest_seal(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        // An export made where no seal key is usable: its manifest is unsealed, so before the
        // evidence was bound into the PDF seal, a consistent rewrite of evidence.json was invisible.
        config(['esign.seal.private_key_path' => '']);
        $directory = $this->extract($this->bundle($envelope));

        // The title is digested nowhere else in the evidence. Edit it and re-list the file.
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $evidence['envelope']['title'] = 'Synthetic altered title';
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $report = $this->verify($directory);

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('NOT-SEALED', $report['by_check']['manifest-seal']['status']);
        $this->assertSame('FAIL', $report['by_check']['seal-binding']['status']);
        $this->assertStringContainsString('altered after sealing', $report['by_check']['seal-binding']['detail']);
        $this->assertSame(1, $report['summary']['FAIL'], $report['output']);

        // An edit to what sealing itself produced is not bound, and says so in seal_binding.not_bound.
        $directory = $this->extract($this->bundle($envelope));
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $evidence['timestamps']['sealing']['sealed_at'] = '2000-01-01T00:00:00Z';
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $report = $this->verify($directory);
        $this->assertSame('PASS', $report['by_check']['seal-binding']['status'], $report['output']);
        $this->assertContains('timestamps.sealing, timestamps.publication, timestamps.publication_note', array_column($evidence['seal_binding']['not_bound'], 'path'));
    }

    public function test_the_seal_binding_reads_a_zero_padded_cms_and_fails_a_truncated_or_garbage_one(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $zipPath = $this->bundle($scenario->envelope->refresh());

        $directory = $this->extract($zipPath);
        $pdf = (string) file_get_contents($directory.'/executed-agreement.pdf');
        [, $b, $c] = SealingFixtures::byteRange($pdf);
        $hex = substr($pdf, $b + 1, $c - $b - 2);

        // The CMS as the PDF holds it: shorter than its reserved /Contents, the rest zero padding.
        $offset = 0;
        $cms = (new Asn1)->readTlv((string) hex2bin($hex), $offset)['raw'];
        $cmsHex = bin2hex($cms);
        $this->assertGreaterThan(strlen($cmsHex), strlen($hex));
        $this->assertSame(str_repeat('0', strlen($hex) - strlen($cmsHex)), substr($hex, strlen($cmsHex)));

        $report = $this->verify($directory);
        $this->assertSame('PASS', $report['by_check']['seal-binding']['status'], $report['output']);

        // The same space holding half of the CMS, then zeros; and holding no CMS at all. Each keeps
        // the file's length and /ByteRange, and is re-listed in the manifest.
        foreach ([
            'truncated' => substr($cmsHex, 0, intdiv(strlen($cmsHex), 2)),
            'garbage' => str_repeat('5a', intdiv(strlen($cmsHex), 2)),
        ] as $case => $replacement) {
            $directory = $this->extract($zipPath);
            $altered = substr_replace($pdf, str_pad($replacement, strlen($hex), '0'), $b + 1, strlen($hex));
            $this->assertSame(strlen($pdf), strlen($altered));
            $this->rewrite($directory, 'executed-agreement.pdf', $altered);

            $report = $this->verify($directory);
            $result = $report['by_check']['seal-binding'];

            $this->assertSame(2, $report['exit'], $case.': '.$report['output']);
            $this->assertSame('FAIL', $result['status'], $case.': '.$report['output']);
            $this->assertStringContainsString('does not verify over its /ByteRange', $result['detail'], $case);
        }
    }

    public function test_a_decoy_byte_range_or_unsigned_bytes_in_the_signature_hole_cannot_pass(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $zipPath = $this->bundle($scenario->envelope->refresh());

        $pdf = (string) file_get_contents($this->extract($zipPath).'/executed-agreement.pdf');
        [$a, $b, $c, $d] = SealingFixtures::byteRange($pdf);
        $real = '/ByteRange ['.$a.' '.$b.' '.$c.' '.$d.']';

        // A decoy claiming the whole of the longer file, appended so it is the last one read.
        $appended = "\n%".$real."\n";
        $claimsAll = '';

        do {
            $previous = $claimsAll;
            $claimsAll = "\n%/ByteRange [".$a.' '.$b.' '.$c.' '.(strlen($pdf) + strlen($previous) - $c)."]\n";
        } while (strlen($claimsAll) !== strlen($previous));

        $this->assertSame(strlen($pdf) + strlen($claimsAll), $c + (int) substr(strrchr(trim($claimsAll, "\n]"), ' '), 1));

        // Inside the signed content, after the signature dictionary (in the XMP packet's padding),
        // a decoy repeating the real numbers, so the range read is unchanged but the bytes are not.
        $padding = strpos($pdf, str_repeat(' ', strlen($real) + 2));
        $this->assertNotFalse($padding);
        $this->assertGreaterThan(strpos($pdf, $real), $padding);
        $inStream = substr_replace($pdf, $real, $padding, strlen($real));

        // The hole is not signed: whitespace in place of the last of its zero padding.
        $hole = substr($pdf, $b + 1, $c - $b - 2);
        $this->assertStringEndsWith('0000', $hole);
        $spaced = substr_replace($pdf, '    ', $c - 5, 4);

        foreach ([
            'an appended decoy repeating the real range' => [$pdf.$appended, 'does not cover the whole file'],
            'an appended decoy claiming the whole file' => [$pdf.$claimsAll, 'does not verify over its /ByteRange'],
            'a decoy written into a stream' => [$inStream, 'does not verify over its /ByteRange'],
            'whitespace in the signature hole' => [$spaced, 'does not verify over its /ByteRange'],
        ] as $case => [$bytes, $why]) {
            $directory = $this->extract($zipPath);
            $this->rewrite($directory, 'executed-agreement.pdf', $bytes);

            $result = $this->verify($directory)['by_check']['seal-binding'];

            $this->assertSame('FAIL', $result['status'], $case.': '.$result['detail']);
            $this->assertStringContainsString($why, $result['detail'], $case);
        }
    }

    public function test_evidence_stripped_of_its_seal_binding_fails_while_the_sealed_pdf_carries_one(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        // An unsealed manifest, so re-listing a rewritten member leaves nothing else to notice.
        config(['esign.seal.private_key_path' => '']);
        $directory = $this->extract($this->bundle($envelope));

        // Strip the binding record from the evidence and update the unsigned digest records, so the
        // export reads like one finalized before the binding. The sealed PDF still carries it.
        $evidence = json_decode((string) file_get_contents($directory.'/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('seal_binding', $evidence);
        unset($evidence['seal_binding']);
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString(EvidenceBinding::XMP_NAMESPACE, (string) file_get_contents($directory.'/executed-agreement.pdf'));

        $report = $this->verify($directory);
        $result = $report['by_check']['seal-binding'];

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('NOT-SEALED', $report['by_check']['manifest-seal']['status']);
        $this->assertSame('FAIL', $result['status'], $report['output']);
        $this->assertStringContainsString('evidence.json records none', $result['detail']);
        $this->assertSame(0, $report['summary']['NOT-PRESENT'], $report['output']);
    }

    public function test_an_export_from_before_the_seal_binding_is_not_present_only_while_its_pdf_seal_verifies(): void
    {
        $fixture = base_path('tests/Fixtures/evidence/pre-seal-binding-export.zip');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($fixture) === true);
        $pdf = (string) $zip->getFromName('executed-agreement.pdf');
        $zip->close();

        [, $b] = SealingFixtures::byteRange($pdf);

        // One byte of the signed content altered, the file's length and /ByteRange kept.
        $at = intdiv($b, 2);
        $altered = substr_replace($pdf, $pdf[$at] === 'A' ? 'B' : 'A', $at, 1);
        $directory = $this->extract($fixture);
        $this->rewrite($directory, 'executed-agreement.pdf', $altered);

        $result = $this->verify($directory)['by_check']['seal-binding'];
        $this->assertSame('FAIL', $result['status'], $result['detail']);
        $this->assertStringContainsString('does not verify over its /ByteRange', $result['detail']);

        // Bytes appended after the seal: the signature no longer covers the file.
        $directory = $this->extract($fixture);
        $this->rewrite($directory, 'executed-agreement.pdf', $pdf."\n%appended\n");

        $result = $this->verify($directory)['by_check']['seal-binding'];
        $this->assertSame('FAIL', $result['status'], $result['detail']);
        $this->assertStringContainsString('does not cover the whole file', $result['detail']);

        // Where the seal cannot be checked, absence of a binding proves nothing either way.
        $report = $this->verify($fixture, [], ['-d', 'disable_functions=openssl_cms_verify']);
        $this->assertSame(0, $report['exit'], $report['output']);
        $this->assertSame('NOT-RECOMPUTABLE', $report['by_check']['seal-binding']['status'], $report['output']);
        $this->assertSame(0, $report['summary']['NOT-PRESENT'], $report['output']);
    }

    public function test_an_export_from_before_the_seal_binding_reports_not_present_and_still_passes(): void
    {
        // Written by the exporter as it was before evidence was bound into the seal, with the
        // synthetic fixture key, and committed unchanged.
        $fixture = base_path('tests/Fixtures/evidence/pre-seal-binding-export.zip');

        $report = $this->verify($fixture);

        $this->assertSame(0, $report['exit'], $report['output']);
        $this->assertSame(0, $report['summary']['FAIL'], $report['output']);
        $this->assertSame(1, $report['summary']['NOT-PRESENT'], $report['output']);
        $this->assertSame('NOT-PRESENT', $report['by_check']['seal-binding']['status']);
        $this->assertStringContainsString('sealed before the evidence was bound into the seal', $report['by_check']['seal-binding']['detail']);
        $this->assertSame('PASS', $report['by_check']['manifest-seal']['status']);
        $this->assertSame('PASS', $report['by_check']['artifact:executed_pdf']['status']);
        $this->assertSame('PASS', $report['by_check']['digest_index']['status']);

        // Its evidence is v2 without a seal_binding, and its PDF carries no binding at all.
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($fixture) === true);
        $evidence = json_decode((string) $zip->getFromName('evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        $pdf = (string) $zip->getFromName('executed-agreement.pdf');
        $zip->close();

        $this->assertSame(2, $evidence['evidence_version']);
        $this->assertArrayNotHasKey('seal_binding', $evidence);
        $this->assertStringNotContainsString(EvidenceBinding::XMP_NAMESPACE, $pdf);

        // The same export with evidence that claims a binding its PDF does not carry is refused.
        $directory = $this->extract($fixture);
        $evidence['seal_binding'] = ['encoding' => EvidenceSealBinding::ENCODING, 'algorithm' => 'sha256', 'sha256' => EvidenceSealBinding::digestOf((string) json_encode($evidence))];
        $this->rewrite($directory, 'evidence.json', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $report = $this->verify($directory);
        $this->assertSame('FAIL', $report['by_check']['seal-binding']['status'], $report['output']);
        $this->assertStringContainsString('carries none', $report['by_check']['seal-binding']['detail']);
    }

    public function test_an_export_carries_a_detached_manifest_signature_by_the_recorded_certificate(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        $zipPath = $this->bundle($envelope);
        $active = SealCertificate::fromPath(SealingFixtures::KEY_ID, base_path('tests/Fixtures/crypto/seal.test.crt'));

        // The signature is a separate member, over the manifest's bytes exactly as the archive
        // holds them, and the manifest names the key and certificate that made it.
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $manifestBytes = (string) $zip->getFromName(EvidenceExporter::MANIFEST);
        $signature = $zip->getFromName(EvidenceExporter::MANIFEST_SIGNATURE);
        $zip->close();

        $this->assertIsString($signature);
        $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($manifest['manifest_seal']['sealed']);
        $this->assertSame(SealingFixtures::KEY_ID, $manifest['manifest_seal']['seal_key_id']);
        $this->assertSame($active->fingerprint, $manifest['manifest_seal']['certificate_sha256']);
        $this->assertSame($active->fingerprint, ManifestSealer::signerFingerprint($manifestBytes, $signature));

        // The script reaches the same signer, from the archive alone.
        $report = $this->verify($zipPath);
        $this->assertSame(0, $report['exit'], $report['output']);
        $this->assertSame('PASS', $report['by_check']['manifest-seal']['status']);
        $this->assertSame($active->fingerprint, $report['by_check']['manifest-seal']['computed']);
        $this->assertArrayNotHasKey('file:'.EvidenceExporter::MANIFEST_SIGNATURE, $report['by_check']);

        // The same holds for an extracted directory.
        $report = $this->verify($this->extract($zipPath));
        $this->assertSame('PASS', $report['by_check']['manifest-seal']['status'], $report['output']);
    }

    public function test_a_tampered_manifest_fails_the_manifest_seal(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $directory = $this->extract($this->bundle($scenario->envelope->refresh()));

        // One byte of the manifest itself, nothing it lists: every file check still passes.
        $manifest = (string) file_get_contents($directory.'/manifest.json');
        file_put_contents($directory.'/manifest.json', str_replace('"exported_at":"', '"exported_at":"1', $manifest));

        $report = $this->verify($directory);

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('FAIL', $report['by_check']['manifest-seal']['status']);
        $this->assertStringContainsString('does not verify', $report['by_check']['manifest-seal']['detail']);
        $this->assertSame(1, $report['summary']['FAIL'], $report['output']);
    }

    public function test_a_tampered_member_relisted_in_the_manifest_is_caught_only_by_the_manifest_seal(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $directory = $this->extract($this->bundle($scenario->envelope->refresh()));

        // The validation report is digested nowhere but the manifest. Edit it and re-list it
        // consistently: before the manifest was sealed, nothing could notice.
        $report = json_decode((string) file_get_contents($directory.'/validation-report.json'), true, 512, JSON_THROW_ON_ERROR);
        $report['failures'] = ['synthetic edit after export'];
        $this->rewrite($directory, 'validation-report.json', json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $result = $this->verify($directory);

        $this->assertSame(2, $result['exit'], $result['output']);
        $this->assertSame('PASS', $result['by_check']['file:validation-report.json']['status']);
        $this->assertSame('FAIL', $result['by_check']['manifest-seal']['status']);
        $this->assertSame(1, $result['summary']['FAIL'], $result['output']);
    }

    public function test_a_manifest_re_signed_by_another_certificate_or_stripped_of_its_signature_fails(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $zipPath = $this->bundle($scenario->envelope->refresh());

        // Rewritten and re-signed with a key the manifest does not name: the signature verifies,
        // but its certificate is not the recorded one.
        $directory = $this->extract($zipPath);
        $this->rewrite($directory, 'validation-report.json', '{"synthetic":"replacement"}');
        $other = SealingFixtures::materialB();
        file_put_contents(
            $directory.'/'.EvidenceExporter::MANIFEST_SIGNATURE,
            (new ManifestSealer(static fn () => $other))->sign((string) file_get_contents($directory.'/manifest.json'), $other->certificateFingerprint),
        );

        $report = $this->verify($directory);
        $seal = $report['by_check']['manifest-seal'];

        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('FAIL', $seal['status']);
        $this->assertSame($other->certificateFingerprint, $seal['computed']);
        $this->assertStringContainsString('the manifest records', $seal['detail']);

        // The signature removed while the manifest still says it is sealed.
        $directory = $this->extract($zipPath);
        unlink($directory.'/'.EvidenceExporter::MANIFEST_SIGNATURE);

        $report = $this->verify($directory);
        $this->assertSame(2, $report['exit'], $report['output']);
        $this->assertSame('FAIL', $report['by_check']['manifest-seal']['status']);
    }

    public function test_after_a_rotation_an_old_envelope_exports_signed_by_the_current_key_with_its_own_pdf_certificate(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        $keyA = SealCertificate::fromPath(SealingFixtures::KEY_ID, base_path('tests/Fixtures/crypto/seal.test.crt'));
        $keyB = SealCertificate::fromPath(SealingFixtures::KEY_ID_B, base_path('tests/Fixtures/crypto/seal-b.test.crt'));

        // Rotate: key B is active; key A keeps only its certificate, as a retired key.
        config([
            'esign.seal.key_id' => SealingFixtures::KEY_ID_B,
            'esign.seal.certificate_path' => base_path('tests/Fixtures/crypto/seal-b.test.crt'),
            'esign.seal.private_key_path' => base_path('tests/Fixtures/crypto/seal-b.test.pkey'),
            'esign.seal.chain_path' => base_path('tests/Fixtures/crypto/root-b.test.crt'),
            'esign.seal.retired_keys' => [[
                'key_id' => SealingFixtures::KEY_ID,
                'certificate_path' => base_path('tests/Fixtures/crypto/seal.test.crt'),
                'chain_path' => base_path('tests/Fixtures/crypto/root.test.crt'),
            ]],
        ]);

        $zipPath = $this->bundle($envelope);
        $report = $this->verify($zipPath);

        $this->assertSame(0, $report['exit'], $report['output']);

        // The PDF seal is still attributed to key A, and A's certificate is the one bundled...
        $this->assertSame('PASS', $report['by_check']['seal-certificate']['status']);
        $this->assertSame($keyA->fingerprint, $report['by_check']['seal-certificate']['computed']);

        // ...and its seal binding is checked against that same historical certificate...
        $this->assertSame('PASS', $report['by_check']['seal-binding']['status'], $report['output']);

        // ...while the manifest is signed by key B, the key active at export time.
        $this->assertSame('PASS', $report['by_check']['manifest-seal']['status']);
        $this->assertSame($keyB->fingerprint, $report['by_check']['manifest-seal']['computed']);
        $this->assertStringContainsString(SealingFixtures::KEY_ID_B, $report['by_check']['manifest-seal']['detail']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $manifest = json_decode((string) $zip->getFromName(EvidenceExporter::MANIFEST), true, 512, JSON_THROW_ON_ERROR);
        $zip->close();

        $this->assertSame(SealingFixtures::KEY_ID, $manifest['seal_key_id']);
        $this->assertSame($keyA->fingerprint, $manifest['seal_certificate_sha256']);
        $this->assertSame(SealingFixtures::KEY_ID_B, $manifest['manifest_seal']['seal_key_id']);
        $this->assertSame($keyB->fingerprint, $manifest['manifest_seal']['certificate_sha256']);
    }

    public function test_an_export_made_without_a_usable_seal_key_says_its_manifest_is_not_sealed(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();

        // The deployment loses its seal key after the agreement was sealed (or never had one,
        // as in development). The evidence is intact, so the export is still written.
        config(['esign.seal.private_key_path' => '']);

        $zipPath = $this->bundle($envelope);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);
        $this->assertFalse($zip->locateName(EvidenceExporter::MANIFEST_SIGNATURE));
        $manifest = json_decode((string) $zip->getFromName(EvidenceExporter::MANIFEST), true, 512, JSON_THROW_ON_ERROR);
        $zip->close();

        $this->assertFalse($manifest['manifest_seal']['sealed']);
        $this->assertStringContainsString('ESIGN_SEAL_PRIVATE_KEY_PATH is empty', $manifest['manifest_seal']['reason']);
        $this->assertStringContainsString('This manifest is NOT sealed', implode(' ', $manifest['notes']));
        $this->assertStringNotContainsString(base_path(), json_encode($manifest, JSON_UNESCAPED_SLASHES) ?: '');

        // The verifier says so, as its own status: not a pass, and not a failure.
        $report = $this->verify($zipPath);

        $this->assertSame(0, $report['exit'], $report['output']);
        $this->assertSame('NOT-SEALED', $report['by_check']['manifest-seal']['status']);
        $this->assertStringContainsString('ESIGN_SEAL_PRIVATE_KEY_PATH is empty', $report['by_check']['manifest-seal']['detail']);
        $this->assertSame(1, $report['summary']['NOT-SEALED']);
        $this->assertSame(0, $report['summary']['FAIL']);

        // A sealed-looking signature added beside an unsealed manifest is not believed either.
        $directory = $this->extract($zipPath);
        file_put_contents($directory.'/'.EvidenceExporter::MANIFEST_SIGNATURE, 'not a signature');
        $this->assertSame('FAIL', $this->verify($directory)['by_check']['manifest-seal']['status']);
    }

    public function test_require_sealed_passes_a_sealed_export_and_changes_nothing_without_the_flag(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $zipPath = $this->bundle($scenario->envelope->refresh());

        $required = $this->verify($zipPath, ['--require-sealed']);

        $this->assertSame(0, $required['exit'], $required['output']);
        $this->assertSame('PASS', $required['by_check']['manifest-seal']['status']);
        $this->assertSame('PASS', $required['by_check']['require-sealed']['status']);
        $this->assertSame(0, $required['summary']['FAIL']);

        // Without the flag the report is the one it always was: no extra check, the same counts.
        $plain = $this->verify($zipPath);

        $this->assertSame(0, $plain['exit'], $plain['output']);
        $this->assertArrayNotHasKey('require-sealed', $plain['by_check']);
        $this->assertSame($required['summary']['PASS'] - 1, $plain['summary']['PASS']);
    }

    public function test_require_sealed_fails_an_export_whose_signature_was_stripped(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $zipPath = $this->bundle($scenario->envelope->refresh());

        // Someone deletes the signature and edits the manifest to say it was never sealed: every
        // other check still passes, and on its own the result reads like an honest unsealed export.
        $directory = $this->extract($zipPath);
        unlink($directory.'/'.EvidenceExporter::MANIFEST_SIGNATURE);
        $this->editManifest($directory, static function (array $manifest): array {
            $manifest['manifest_seal'] = ['sealed' => false, 'reason' => 'synthetic: no seal key configured.'];

            return $manifest;
        });

        $plain = $this->verify($directory);
        $this->assertSame(0, $plain['exit'], $plain['output']);
        $this->assertSame('NOT-SEALED', $plain['by_check']['manifest-seal']['status']);
        $this->assertArrayNotHasKey('require-sealed', $plain['by_check']);

        $required = $this->verify($directory, ['--require-sealed']);
        $this->assertSame(2, $required['exit'], $required['output']);
        $this->assertSame('NOT-SEALED', $required['by_check']['manifest-seal']['status']);
        $this->assertSame('FAIL', $required['by_check']['require-sealed']['status']);
        $this->assertStringContainsString('manifest-seal is NOT-SEALED', $required['by_check']['require-sealed']['detail']);
        $this->assertSame(1, $required['summary']['FAIL'], $required['output']);

        // The human-readable run says so too.
        $process = new Process([PHP_BINARY, base_path('scripts/verify-evidence.php'), $directory, '--require-sealed']);
        $process->run();
        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('--require-sealed was given and the manifest seal did not pass', $process->getOutput());

        // The same with the seal block removed altogether, as an export from before manifests
        // were sealed would read.
        $directory = $this->extract($zipPath);
        unlink($directory.'/'.EvidenceExporter::MANIFEST_SIGNATURE);
        $this->editManifest($directory, static function (array $manifest): array {
            unset($manifest['manifest_seal']);

            return $manifest;
        });

        $this->assertSame(0, $this->verify($directory)['exit']);

        $required = $this->verify($directory, ['--require-sealed']);
        $this->assertSame(2, $required['exit'], $required['output']);
        $this->assertSame('NOT-SEALED', $required['by_check']['manifest-seal']['status']);
        $this->assertSame('FAIL', $required['by_check']['require-sealed']['status']);
    }

    public function test_require_sealed_fails_an_export_written_without_a_seal_key(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $envelope = $scenario->envelope->refresh();
        config(['esign.seal.private_key_path' => '']);

        $zipPath = $this->bundle($envelope);

        $this->assertSame(0, $this->verify($zipPath)['exit']);

        $required = $this->verify($zipPath, ['--require-sealed']);
        $this->assertSame(2, $required['exit'], $required['output']);
        $this->assertSame('NOT-SEALED', $required['by_check']['manifest-seal']['status']);
        $this->assertStringContainsString('ESIGN_SEAL_PRIVATE_KEY_PATH is empty', $required['by_check']['manifest-seal']['detail']);
        $this->assertSame('FAIL', $required['by_check']['require-sealed']['status']);
    }

    public function test_require_sealed_fails_when_the_signature_cannot_be_checked(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);
        $zipPath = $this->bundle($scenario->envelope->refresh());

        // A PHP without the CMS function, as one without the openssl extension: the signature is
        // there, but nothing here can check it.
        $withoutCms = ['-d', 'disable_functions=openssl_cms_verify'];

        $plain = $this->verify($zipPath, [], $withoutCms);
        $this->assertSame(0, $plain['exit'], $plain['output']);
        $this->assertSame('NOT-RECOMPUTABLE', $plain['by_check']['manifest-seal']['status']);

        $required = $this->verify($zipPath, ['--require-sealed'], $withoutCms);
        $this->assertSame(2, $required['exit'], $required['output']);
        $this->assertSame('NOT-RECOMPUTABLE', $required['by_check']['manifest-seal']['status']);
        $this->assertSame('FAIL', $required['by_check']['require-sealed']['status']);
        $this->assertStringContainsString('could not be checked', $required['by_check']['require-sealed']['detail']);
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

    /**
     * Rewrite manifest.json in an extracted export, leaving every file it lists alone.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     */
    private function editManifest(string $directory, callable $edit): void
    {
        $manifest = json_decode((string) file_get_contents($directory.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);

        file_put_contents($directory.'/manifest.json', json_encode($edit($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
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
     * @param  list<string>  $options  extra verifier options, such as --require-sealed
     * @param  list<string>  $php  options for the `php` binary itself, before the script
     * @return array{exit: int, output: string, summary: array<string, int>, by_check: array<string, array{status: string, check: string, detail: string, computed?: string}>}
     */
    private function verify(string $path, array $options = [], array $php = []): array
    {
        $process = new Process([PHP_BINARY, ...$php, base_path('scripts/verify-evidence.php'), $path, '--json', ...$options]);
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

<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Contracts\PdfSealer;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\EvidenceSealBinding;
use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;
use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Evidence\Sealing\EvidenceBinding;
use App\Domain\Evidence\Sealing\Exceptions\SealFailedException;
use App\Domain\Evidence\Sealing\SealedArtifact;
use App\Domain\Evidence\Sealing\SealRequest;
use App\Domain\Evidence\Sealing\TcLibPdfArtifactValidator;
use App\Domain\Evidence\Sealing\ValidationReport;
use App\Domain\Signing\Envelopes\EnvelopeState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CmsVerification;
use Tests\Support\FinalizationScenario;
use Tests\Support\SealingFixtures;
use Tests\TestCase;

/**
 * The PDF seal commits to the evidence (esign.seal-binding.v1, docs/evidence/finalization.md).
 *
 * Before sealing, a digest of the part of evidence.json that exists before there is a seal is
 * written into the executed PDF's XMP metadata; the seal's /ByteRange covers it. The pairing is
 * checked again before anything is published, and the PDF still validates exactly as before.
 */
class SealBindingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sealed_pdf_carries_the_evidence_digest_inside_its_signed_byte_range(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);

        $pdf = $this->published($scenario, ArtifactKind::ExecutedPdf);
        $evidenceJson = $this->published($scenario, ArtifactKind::EvidenceJson);
        $evidence = json_decode($evidenceJson, true, 512, JSON_THROW_ON_ERROR);

        // The evidence says what it is bound by, and the digest is the one its own bytes reproduce.
        $digest = EvidenceSealBinding::digestOf($evidenceJson);
        $this->assertSame(EvidenceSealBinding::ENCODING, $evidence['seal_binding']['encoding']);
        $this->assertSame('sha256', $evidence['seal_binding']['algorithm']);
        $this->assertSame($digest, $evidence['seal_binding']['sha256']);
        $this->assertSame(EvidenceSealBinding::BOUND, $evidence['seal_binding']['bound']);
        $this->assertContains('seal_binding', array_column($evidence['seal_binding']['not_bound'], 'path'));

        // The PDF carries that digest once, in its XMP metadata, wholly inside a signed segment.
        $property = '<'.EvidenceBinding::XMP_PREFIX.':EvidenceDigest>'.$digest.'</'.EvidenceBinding::XMP_PREFIX.':EvidenceDigest>';
        $this->assertSame(1, substr_count($pdf, $property));
        $this->assertSame(1, substr_count($pdf, EvidenceBinding::XMP_NAMESPACE));

        $offset = (int) strpos($pdf, $property);
        [$a, $b, $c, $d] = SealingFixtures::byteRange($pdf);
        $this->assertSame(0, $a);
        $this->assertSame(strlen($pdf), $c + $d);
        $this->assertTrue(
            ($offset >= $a && $offset + strlen($property) <= $a + $b) || ($offset >= $c && $offset + strlen($property) <= $c + $d),
            'the bound digest lies inside the signature /ByteRange',
        );

        // And the seal validates exactly as it did without it: in-process, and through OpenSSL.
        $report = app(ArtifactValidator::class)->validate($pdf);

        // The range the validator verified the CMS over is the one the binding is checked against.
        $this->assertSame([$a, $b, $c, $d], $report->byteRange);
        $read = EvidenceBinding::readSigned($pdf, $report);
        $this->assertNotNull($read);
        $this->assertSame(EvidenceSealBinding::ENCODING, $read->encoding);
        $this->assertSame($digest, $read->digest);
        $this->assertTrue($report->isValid(), implode('; ', $report->failures));
        $this->assertSame(AssuranceLevel::PadesBB, $report->reachedLevel());
        $this->assertTrue($report->coversWholeFile);
        $this->assertSame(1, $report->revisions);
        $this->assertTrue(CmsVerification::verifies($pdf));
    }

    public function test_the_digest_covers_the_pre_seal_evidence_and_nothing_sealing_produces(): void
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);

        $evidenceJson = $this->published($scenario, ArtifactKind::EvidenceJson);
        $digest = EvidenceSealBinding::digestOf($evidenceJson);
        $edit = static function (string $json, \Closure $change): string {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $change($decoded);

            return (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        };

        // Bound: any edit to what existed before the seal changes the digest.
        foreach ([
            'title' => static function (object $e): void {
                $e->envelope->title = 'Synthetic altered title';
            },
            'acceptance time' => static function (object $e): void {
                $e->attestation_chain[0]->accepted_at = '2000-01-01T00:00:00.000000Z';
            },
            'material values' => static function (object $e): void {
                $e->material_values->canonical_json = '{}';
            },
            'completion report digest' => static function (object $e): void {
                foreach ($e->artifacts as $artifact) {
                    if ($artifact->kind === 'completion_report') {
                        $artifact->sha256 = str_repeat('0', 64);
                    }
                }
            },
            'limitations' => static function (object $e): void {
                $e->limitations = [];
            },
        ] as $what => $change) {
            $this->assertNotSame($digest, EvidenceSealBinding::digestOf($edit($evidenceJson, $change)), $what.' is bound');
        }

        // Not bound: what only sealing (or publication) produces, and the binding's own description.
        foreach ([
            'executed PDF digest' => static function (object $e): void {
                foreach ($e->artifacts as $artifact) {
                    if ($artifact->kind === 'executed_pdf') {
                        $artifact->sha256 = str_repeat('0', 64);
                    }
                }
            },
            'validation report' => static function (object $e): void {
                $e->validation_report->failures = ['synthetic'];
            },
            'seal' => static function (object $e): void {
                $e->seal->assurance_level_reached = null;
            },
            'sealing time' => static function (object $e): void {
                $e->timestamps->sealing->sealed_at = '2000-01-01T00:00:00Z';
            },
            'seal binding section' => static function (object $e): void {
                unset($e->seal_binding);
            },
        ] as $what => $change) {
            $this->assertSame($digest, EvidenceSealBinding::digestOf($edit($evidenceJson, $change)), $what.' is not bound');
        }
    }

    public function test_a_sealer_that_does_not_write_the_binding_publishes_nothing(): void
    {
        $scenario = FinalizationScenario::signed();

        // A sealer that seals perfectly well, but drops the binding it was asked to write.
        $real = app(PdfSealer::class);
        $forgetful = new class($real) implements PdfSealer
        {
            public function __construct(private readonly PdfSealer $inner) {}

            public function seal(SealRequest $request): SealedArtifact
            {
                return $this->inner->seal(new SealRequest(
                    pdf: $request->pdf,
                    level: $request->level,
                    reason: $request->reason,
                    location: $request->location,
                    contactInfo: $request->contactInfo,
                ));
            }

            public function preflight(AssuranceLevel $level): void
            {
                $this->inner->preflight($level);
            }
        };

        try {
            $scenario->finalizer(sealer: $forgetful)->finalize($scenario->envelope);
            $this->fail('A sealed PDF without the evidence binding must not be published.');
        } catch (FinalizationException $failure) {
            $this->assertStringContainsString('evidence binding', $failure->getMessage());
        }

        $this->assertSame(EnvelopeState::FinalizationFailed, $scenario->envelope->refresh()->state);
        $this->assertSame(0, Artifact::query()->count());
    }

    public function test_a_binding_outside_the_signed_range_or_written_twice_is_refused(): void
    {
        $binding = new EvidenceBinding(EvidenceSealBinding::ENCODING, 'sha256', hash('sha256', 'synthetic evidence'));

        // Sealed with no binding, then one appended after the seal, as an incremental update would.
        $validator = new TcLibPdfArtifactValidator;
        $unbound = SealingFixtures::seal()->pdf;
        $this->assertNull(EvidenceBinding::readSigned($unbound, $validator->validate($unbound)));

        $appended = $unbound."\n".$binding->xmp()."\n";

        try {
            EvidenceBinding::readSigned($appended, $validator->validate($appended));
            $this->fail('A binding outside the /ByteRange must not be read as sealed.');
        } catch (SealFailedException $refused) {
            $this->assertStringContainsString('does not lie inside a signature /ByteRange', $refused->getMessage());
        }

        // Sealed with a binding, then a second one appended to shadow it.
        $bound = SealingFixtures::sealer()->seal(new SealRequest(
            pdf: SealingFixtures::syntheticPdf(),
            level: AssuranceLevel::PadesBB,
            evidenceBinding: $binding,
        ))->pdf;

        $report = $validator->validate($bound);
        $this->assertTrue($report->isValid());
        $read = EvidenceBinding::readSigned($bound, $report);
        $this->assertNotNull($read);
        $this->assertTrue($binding->equals($read));

        // The same bytes vouch for nothing unless the validator verified the CMS over their range:
        // a report that is not valid, or that verified another file's range, is refused.
        foreach ([
            'unverified' => new ValidationReport(...[...get_object_vars($report), 'cryptographicallySound' => false]),
            'no range' => new ValidationReport(...[...get_object_vars($report), 'byteRange' => null]),
            'another range' => new ValidationReport(...[...get_object_vars($report), 'byteRange' => [0, 10, strlen($bound) - 5, 5]]),
        ] as $case => $other) {
            try {
                EvidenceBinding::readSigned($bound, $other);
                $this->fail($case.': a binding outside a verified signed range must not be read as sealed.');
            } catch (SealFailedException $refused) {
                $this->assertStringContainsString('does not lie inside a signature /ByteRange', $refused->getMessage(), $case);
            }
        }

        $this->expectException(SealFailedException::class);
        $this->expectExceptionMessage('more than one');
        $shadowed = $bound."\n".(new EvidenceBinding(EvidenceSealBinding::ENCODING, 'sha256', str_repeat('a', 64)))->xmp();
        EvidenceBinding::readSigned($shadowed, $validator->validate($shadowed));
    }

    private function published(FinalizationScenario $scenario, ArtifactKind $kind): string
    {
        $artifact = Artifact::query()
            ->where('envelope_id', $scenario->envelope->getKey())
            ->where('kind', $kind->value)
            ->firstOrFail();

        return (string) Storage::disk('documents')->get($artifact->path);
    }
}

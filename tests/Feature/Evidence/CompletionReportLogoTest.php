<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\CompletionReport;
use App\Domain\Evidence\Finalization\CompletionReportDocument;
use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;
use App\Domain\Evidence\Finalization\FinalizationInput;
use App\Domain\Evidence\Finalization\FinalizationRun;
use App\Domain\Evidence\Finalization\FinalizationRunState;
use App\Domain\Identity\Branding\BrandResolver;
use App\Domain\Identity\Branding\LogoStore;
use App\Domain\Identity\Branding\WorkspaceBranding;
use App\Domain\Signing\Envelopes\EnvelopeState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FinalizationScenario;
use Tests\TestCase;

final class CompletionReportLogoTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('logos')]
    public function test_the_report_and_sealed_agreement_embed_the_workspace_logo(int $width, int $height, bool $jpeg): void
    {
        $scenario = FinalizationScenario::signed();
        $this->setLogo($scenario, $width, $height, $jpeg);

        $scenario->finalizer()->finalize($scenario->envelope);

        $this->assertReportTextIsReadable($this->artifactBytes($scenario, ArtifactKind::CompletionReport));

        foreach ([ArtifactKind::CompletionReport, ArtifactKind::ExecutedPdf] as $kind) {
            $bytes = $this->artifactBytes($scenario, $kind);
            $this->assertSame(1, preg_match('/\/Subtype\s*\/Image\b[^>]*\/Width\s+'.$width.'\b[^>]*\/Height\s+'.$height.'\b/s', $bytes), 'The actual PDF must embed the captured logo.');
        }

        $validation = app(ArtifactValidator::class)->validate($this->artifactBytes($scenario, ArtifactKind::ExecutedPdf));
        $this->assertTrue($validation->isValid(), implode('; ', $validation->failures));
        $this->assertSame(EnvelopeState::Completed, $scenario->envelope->refresh()->state);

        // Completed artifacts are immutable, even after a workspace changes its branding.
        $report = $this->artifactBytes($scenario, ArtifactKind::CompletionReport);
        $this->setLogo($scenario, 40, 120);
        $this->expectException(FinalizationException::class);
        $this->expectExceptionMessage('state "completed"');

        try {
            $scenario->finalizer()->finalize($scenario->envelope);
        } finally {
            $this->assertSame($report, $this->artifactBytes($scenario, ArtifactKind::CompletionReport));
        }
    }

    /** @return array<string, array{int, int, bool}> */
    public static function logos(): array
    {
        return [
            'landscape PNG' => [120, 40, false],
            'portrait PNG' => [40, 120, false],
            'wide PNG' => [1000, 100, false],
            'JPEG' => [120, 40, true],
        ];
    }

    public function test_logo_bytes_are_captured_once_and_only_their_digest_is_persisted(): void
    {
        $scenario = FinalizationScenario::signed();
        $withoutLogo = FinalizationInput::capture($scenario->envelope);
        $branding = $this->setLogo($scenario, 120, 40);
        $captured = FinalizationInput::capture($scenario->envelope);
        $bytes = Storage::disk('documents')->get($branding->logo_storage_key);

        $this->assertArrayHasKey('brand_logo_sha256', $captured->toArray());
        $this->assertSame(hash('sha256', $bytes), $captured->toArray()['brand_logo_sha256']);
        $this->assertStringNotContainsString(base64_encode($bytes), json_encode($captured->toArray(), JSON_THROW_ON_ERROR));
        $this->assertNotSame($withoutLogo->digest(), $captured->digest());

        $this->setLogo($scenario, 40, 120);
        $this->assertNotSame($captured->digest(), FinalizationInput::capture($scenario->envelope)->digest());
        Storage::disk('documents')->delete($branding->logo_storage_key);

        // Render solely from the read input: no URL fetch or later storage lookup.
        $report = CompletionReport::build($captured, 'synthetic-key', str_repeat('f', 64));
        $pdf = app(CompletionReportDocument::class)->render($report);
        $this->assertSame(1, preg_match('/\/Subtype\s*\/Image\b[^>]*\/Width\s+120\b[^>]*\/Height\s+40\b/s', $pdf));
    }

    public function test_a_missing_configured_logo_refuses_finalization(): void
    {
        $scenario = FinalizationScenario::signed();
        $branding = $this->setLogo($scenario, 120, 40);
        Storage::disk('documents')->delete($branding->logo_storage_key);

        $this->expectException(FinalizationException::class);
        $this->expectExceptionMessage('workspace logo');

        try {
            $scenario->finalizer()->finalize($scenario->envelope);
        } finally {
            $this->assertSame(EnvelopeState::FinalizationFailed, $scenario->envelope->refresh()->state);
            $this->assertSame(0, Artifact::query()->where('envelope_id', $scenario->envelope->getKey())->count());
            $run = FinalizationRun::query()->where('envelope_id', $scenario->envelope->getKey())->firstOrFail();
            $this->assertSame(FinalizationRunState::Failed, $run->state);
            $this->assertStringContainsString('Restore or remove the logo', $run->error);
            $this->assertTrue($run->input_snapshot['brand_logo_unavailable']);
        }
    }

    public function test_a_logo_whose_bytes_do_not_match_its_digest_is_refused(): void
    {
        $scenario = FinalizationScenario::signed();
        $branding = $this->setLogo($scenario, 120, 40);
        Storage::disk('documents')->put($branding->logo_storage_key, 'synthetic-corrupt-logo');

        $this->expectException(FinalizationException::class);
        $this->expectExceptionMessage('workspace logo');
        try {
            $scenario->finalizer()->finalize($scenario->envelope);
        } finally {
            $this->assertSame(EnvelopeState::FinalizationFailed, $scenario->envelope->refresh()->state);
            $run = FinalizationRun::query()->where('envelope_id', $scenario->envelope->getKey())->firstOrFail();
            $this->assertSame(FinalizationRunState::Failed, $run->state);
            $this->assertStringContainsString('Restore or remove the logo', $run->error);
            $this->assertSame(0, Artifact::query()->where('envelope_id', $scenario->envelope->getKey())->count());
        }
    }

    public function test_no_logo_keeps_the_existing_snapshot_shape_and_report(): void
    {
        $scenario = FinalizationScenario::signed();
        $input = FinalizationInput::capture($scenario->envelope);
        $this->assertArrayNotHasKey('brand_logo_sha256', $input->toArray());
        $scenario->finalizer()->finalize($scenario->envelope);
        $this->assertStringNotContainsString('/Subtype /Image', $this->artifactBytes($scenario, ArtifactKind::CompletionReport));
        $this->assertReportTextIsReadable($this->artifactBytes($scenario, ArtifactKind::CompletionReport));
    }

    private function assertReportTextIsReadable(string $pdf): void
    {
        // Capture up to `endstream` and try the possible end-of-line markers in turn. Stripping
        // `\r?\n` in the pattern would also eat a 0x0D that is the last byte of the deflated data,
        // which happens whenever the compressed bytes end that way, so the content would not
        // inflate and the test would fail on some report contents and not others.
        preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $streams);

        foreach ($streams[1] as $raw) {
            $content = false;

            foreach ([substr($raw, 0, -2), substr($raw, 0, -1), $raw] as $stream) {
                $content = @gzuncompress($stream);

                if (is_string($content)) {
                    break;
                }
            }

            if (is_string($content) && str_contains($content, '(Completion report) Tj')) {
                // A string in a stream is insufficient: PDF viewers require a Tf operator
                // selecting the font before Tj can display it.
                $this->assertMatchesRegularExpression('/\/F\d+ 14\.0+ Tf.*\(Completion report\) Tj/s', $content);
                $this->assertStringContainsString('Sent by', $content);
                $this->assertStringContainsString('Consent policy', $content);

                return;
            }
        }

        $this->fail('The generated report must contain a readable title stream.');
    }

    private function setLogo(FinalizationScenario $scenario, int $width, int $height, bool $jpeg = false): WorkspaceBranding
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 90, 160));
        ob_start();
        if ($jpeg) {
            imagejpeg($image);
        } else {
            imagepng($image);
        }
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        $workspace = $scenario->envelope->workspace()->firstOrFail();
        $stored = app(LogoStore::class)->store($workspace, $bytes);
        $branding = WorkspaceBranding::query()->updateOrCreate(['workspace_id' => $workspace->getKey()], [
            'logo_storage_key' => $stored['storage_key'],
            'logo_sha256' => $stored['sha256'],
            'logo_mime_type' => $stored['mime_type'],
            'logo_width' => $stored['width'],
            'logo_height' => $stored['height'],
        ]);
        app(BrandResolver::class)->forget($workspace);

        return $branding;
    }

    private function artifactBytes(FinalizationScenario $scenario, ArtifactKind $kind): string
    {
        $artifact = Artifact::query()->where('envelope_id', $scenario->envelope->getKey())->where('kind', $kind)->firstOrFail();

        return Storage::disk('documents')->get($artifact->path);
    }
}

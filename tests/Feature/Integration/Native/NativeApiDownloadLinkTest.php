<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Native;

use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Native\EnvelopeDownloadLinks;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Support\FirmaFacadeScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;
use ZipArchive;

/**
 * `GET /envelopes/{envelope}/download-links` and the signed route its links point at.
 *
 * Pinned: a link is issued only to a credential that could download the file itself, it names
 * one file of one envelope, it works without a credential until it expires and not after, an
 * edited link does not work at all, and the bytes are the recorded ones.
 */
class NativeApiDownloadLinkTest extends TestCase
{
    use RefreshDatabase;

    private FirmaFacadeScenario $scenario;

    private Envelope $envelope;

    private IssuedServiceCredential $credential;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = FirmaFacadeScenario::create();
        $this->envelope = $this->scenario->completed();
        $this->credential = $this->scenario->credential([Scope::EnvelopesRead]);
    }

    public function test_every_published_artifact_and_the_evidence_bundle_get_a_link(): void
    {
        $this->freezeTime();

        $response = $this->links()->assertOk();

        $this->assertSame(now()->addMinutes(EnvelopeDownloadLinks::TTL_MINUTES)->toIso8601String(), $response->json('expires_at'));

        $links = $response->json('links');
        $artifacts = Artifact::query()
            ->where('envelope_id', $this->envelope->getKey())
            ->whereNotNull('published_at')
            ->get()
            ->keyBy('public_id');

        $this->assertCount($artifacts->count() + 1, $links);

        foreach (array_slice($links, 0, -1) as $link) {
            $artifact = $artifacts[$link['artifact_id']];

            $this->assertSame($artifact->kind->value, $link['kind']);
            $this->assertSame($artifact->sha256, $link['sha256']);
            $this->assertSame($artifact->bytes, $link['bytes']);
            $this->assertStringStartsWith(url('/api/v1/downloads/'.$this->envelope->public_id.'/'.$artifact->public_id).'?', $link['url']);

            // Ours, not the object store's: no storage path, no disk.
            $this->assertStringNotContainsString($artifact->path, $link['url']);
        }

        $bundle = end($links);
        $this->assertSame('evidence_bundle', $bundle['kind']);
        $this->assertNull($bundle['artifact_id']);
        $this->assertSame('application/zip', $bundle['content_type']);
        $this->assertSame(EnvelopeDownloadLinks::evidenceBundleFilename($this->envelope), $bundle['filename']);
    }

    public function test_a_link_streams_the_recorded_bytes_without_a_credential(): void
    {
        $link = collect($this->links()->json('links'))->firstWhere('kind', 'executed_pdf');

        $response = $this->get($link['url'])->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame($link['sha256'], $response->headers->get('X-Artifact-Sha256'));
        $this->assertSame($link['sha256'], hash('sha256', $response->streamedContent()));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_the_evidence_bundle_link_streams_the_zip(): void
    {
        $link = collect($this->links()->json('links'))->firstWhere('kind', 'evidence_bundle');

        $response = $this->get($link['url'])->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'bundle');
        file_put_contents($path, $response->streamedContent());

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $this->assertNotFalse($zip->locateName('manifest.json'));
        $zip->close();
        unlink($path);

        $this->assertStringContainsString($link['filename'], (string) $response->headers->get('Content-Disposition'));
    }

    public function test_an_expired_link_is_refused(): void
    {
        $link = collect($this->links()->json('links'))->firstWhere('kind', 'executed_pdf');

        $this->travel(EnvelopeDownloadLinks::TTL_MINUTES + 1)->minutes();

        $this->getJson($link['url'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
    }

    public function test_an_edited_link_is_refused(): void
    {
        $links = collect($this->links()->json('links'));
        $pdf = $links->firstWhere('kind', 'executed_pdf');
        $report = $links->firstWhere('kind', 'completion_report');

        // Another file of the same envelope, under the first file's signature.
        $swapped = str_replace($pdf['artifact_id'], $report['artifact_id'], $pdf['url']);
        $this->getJson($swapped)->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credential');

        // A later expiry under the same signature.
        $extended = preg_replace('/expires=\d+/', 'expires='.(now()->addDay()->getTimestamp()), $pdf['url']);
        $this->getJson((string) $extended)->assertUnauthorized();

        // No signature at all.
        $this->getJson(strtok($pdf['url'], '?'))->assertUnauthorized();
    }

    public function test_a_link_to_an_artifact_that_no_longer_exists_is_not_found(): void
    {
        $url = URL::temporarySignedRoute(EnvelopeDownloadLinks::ROUTE, now()->addMinutes(5), [
            'envelope' => $this->envelope->public_id,
            'artifact' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        ]);

        $this->getJson($url)->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_links_need_the_read_scope_and_the_envelope_in_this_workspace(): void
    {
        $this->links($this->scenario->credential([Scope::EnvelopesWrite]))
            ->assertForbidden()
            ->assertJsonPath('error.details.required_scope', 'envelopes:read');

        $foreign = NativeApiScenario::create()->credential([Scope::EnvelopesRead]);
        $this->links($foreign)->assertNotFound()->assertJsonPath('error.code', 'not_found');

        $this->getJson('/api/v1/envelopes/'.$this->envelope->public_id.'/download-links')->assertUnauthorized();
    }

    public function test_an_unfinished_envelope_has_no_links(): void
    {
        $sent = $this->scenario->sent();

        $this->getJson('/api/v1/envelopes/'.$sent->public_id.'/download-links', NativeApiScenario::headers($this->credential))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'not_completed');
    }

    private function links(?IssuedServiceCredential $credential = null): TestResponse
    {
        return $this->getJson(
            '/api/v1/envelopes/'.$this->envelope->public_id.'/download-links',
            NativeApiScenario::headers($credential ?? $this->credential),
        );
    }
}

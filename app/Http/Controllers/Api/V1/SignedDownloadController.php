<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ArtifactLocator;
use App\Domain\Integration\Native\EnvelopeDownloadLinks;
use App\Domain\Signing\Models\Envelope;
use App\Http\Controllers\Concerns\StreamsEnvelopeArtifacts;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /api/v1/downloads/{envelope}/{artifact}`: the bytes behind a link
 * `GET /envelopes/{envelope}/download-links` issued.
 *
 * No credential: the signature is the authority, checked by the `signed` middleware before
 * this runs, and it covers the envelope, the artifact, and the expiry
 * ({@see EnvelopeDownloadLinks}). Everything after that is the authenticated download: the
 * envelope is resolved again from its id, it must still be completed, and the artifact must
 * still be one the locator publishes. A link to something that has since gone answers `404`.
 */
class SignedDownloadController extends Controller
{
    use StreamsEnvelopeArtifacts;

    public function __construct(
        private readonly ArtifactLocator $artifacts,
        private readonly EvidenceExporter $exporter,
    ) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $envelope = Envelope::query()
            ->where('public_id', (string) $request->route('envelope'))
            ->first() ?? throw ApiException::notFound('envelope');

        $artifact = (string) $request->route('artifact');

        return $artifact === EnvelopeDownloadLinks::EVIDENCE_BUNDLE
            ? $this->streamEvidenceBundle($envelope)
            : $this->streamArtifact($envelope, $artifact);
    }

    protected function artifactLocator(): ArtifactLocator
    {
        return $this->artifacts;
    }

    protected function evidenceExporter(): EvidenceExporter
    {
        return $this->exporter;
    }
}

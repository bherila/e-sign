<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Integration\Native\ArtifactLocator;
use App\Domain\Integration\Native\EnvelopeDownloadLinks;
use App\Domain\Integration\Native\LocatedArtifact;
use App\Domain\Signing\Models\Envelope;
use App\Http\Controllers\Concerns\StreamsEnvelopeArtifacts;
use App\Http\Requests\Api\V1\EnvelopeRequest;
use App\Http\Resources\Api\V1\ArtifactResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The finished artifacts of a completed envelope, and their bytes.
 *
 * ## Two different refusals, and why they are different
 *
 * An envelope that has not completed answers `409 not_completed`. That is a statement about
 * the envelope: there is nothing to download because nobody has finished signing, or the
 * finalization failed and is visibly failed rather than quietly complete.
 *
 * A **completed** envelope with no artifacts answers `501 unsupported`. That is a statement
 * about this build: finalization has not been implemented yet, so the bytes this API
 * promises do not exist anywhere. Collapsing the two would tell an integrator that a
 * completed agreement is somehow not complete, and answering 200 with an empty list would be
 * the successful no-op AGENTS.md forbids. The seam is
 * {@see ArtifactLocator}; when finalization lands and binds a real locator, this branch
 * stops being reachable with no change here.
 *
 * ## Bytes
 *
 * Streamed through the application, never presigned, on any driver
 * (docs/BLOB_STORAGE.md rule 1). The content type is whatever the producer recorded, sent
 * with `nosniff`, and the response is `private, no-store`: an executed agreement must not sit
 * in a shared cache.
 */
class EnvelopeArtifactController extends ApiController
{
    use StreamsEnvelopeArtifacts;

    public function __construct(
        private readonly ArtifactLocator $artifacts,
        private readonly EvidenceExporter $exporter,
    ) {}

    public function index(EnvelopeRequest $request): JsonResponse
    {
        $envelope = $request->envelope();
        $found = $this->availableArtifacts($envelope);

        return response()->json([
            'data' => array_map(
                fn (LocatedArtifact $artifact): array => (new ArtifactResource($artifact, $envelope))
                    ->resolve($request),
                $found,
            ),
            'meta' => ['next_cursor' => null],
        ]);
    }

    /**
     * Short-lived signed links to the same files, for a caller that has to hand a download to
     * someone without the credential ({@see EnvelopeDownloadLinks}). Refused exactly as the
     * list is until the envelope has completed and its artifacts exist.
     */
    public function links(EnvelopeRequest $request, EnvelopeDownloadLinks $links): JsonResponse
    {
        $envelope = $request->envelope();

        return $this->item($links->issue($envelope, $this->availableArtifacts($envelope)));
    }

    public function download(EnvelopeRequest $request): StreamedResponse
    {
        return $this->streamArtifact($request->envelope(), (string) $request->route('artifact'));
    }

    /**
     * The whole evidence export as one zip.
     *
     * `docs/HANDOFF.md` section 8 requires an export carrying the original, the reviewed
     * revision, the executed PDF, the machine evidence, the completion report, the
     * certificate chain, the validation report, and a statement of what each digest covers.
     * {@see EvidenceExporter} builds exactly that, and the reason it is one route rather
     * than eight is the manifest: a caller that fetched the eight files separately would
     * have to be trusted to assemble the same inventory, and an inventory assembled by the
     * reader is not evidence of anything.
     *
     * The archive is written to a temporary file rather than held in memory — it is the one
     * response whose size is the sum of every artifact plus the original upload — and it is
     * removed on every path out, including the ones a `finally` does not cover. PHP terminates
     * the script at the first write after the peer has gone, and that termination does not
     * unwind the stack, so a client that disconnects mid-transfer would otherwise leave the
     * file behind; the same is true if the response is built and never sent. A shutdown
     * function is what actually holds, so the `finally` is the fast path and the shutdown
     * function is the guarantee.
     */
    public function bundle(EnvelopeRequest $request): StreamedResponse
    {
        return $this->streamEvidenceBundle($request->envelope());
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

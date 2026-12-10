<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Short-lived links to a completed envelope's files, for a caller that cannot present the
 * credential itself: an agent working through the MCP endpoint hands a link to a person or a
 * tool that holds no API key (docs/api/mcp-v1.md). `GET /envelopes/{envelope}/download-links`.
 *
 * ## Why a link at all, when the native API streams everything
 *
 * The rest of this API hands out no URLs: a caller fetches bytes from a route, authenticated
 * with its own credential, every time (docs/BLOB_STORAGE.md rule 1). That stays the way to
 * download. A link is for the one case it cannot serve, and it is narrowed the same way the
 * compatibility facade's download URLs are (App\Domain\Integration\Firma\DownloadUrlIssuer):
 *
 * 1. **It is ours, not the object store's.** The bytes still stream through this application,
 *    on every driver. Nothing is presigned, and no disk name or object path is in the link.
 * 2. **It expires in {@see TTL_MINUTES} minutes**, and the expiry is inside the signature, so
 *    editing the query string cannot extend it.
 * 3. **It names one file of one envelope.** The envelope and the artifact are in the signed
 *    path and nothing else is: no workspace, no credential, no scope. The route re-resolves both
 *    and runs the same refusals as the authenticated download.
 *
 * It is issued only to a credential holding `envelopes:read` for an envelope in its own
 * workspace, which could download the same bytes directly. It is not a bearer token for the
 * API: it cannot list, read, or change anything else.
 */
final class EnvelopeDownloadLinks
{
    /** How long an issued link works. */
    public const TTL_MINUTES = 15;

    /** Route name of the signed streaming endpoint. */
    public const ROUTE = 'api.v1.downloads.show';

    /** The `{artifact}` of the evidence bundle's link: not an artifact id, the whole export. */
    public const EVIDENCE_BUNDLE = 'evidence-bundle';

    /**
     * Every file of a completed envelope, with one expiry shared by all of them.
     *
     * @param  list<LocatedArtifact>  $artifacts  What the artifact locator returned for it.
     * @return array{expires_at: string, links: list<array{kind: string, artifact_id: string|null, document_position: int|null, filename: string, content_type: string, sha256: string|null, bytes: int|null, url: string}>}
     */
    public function issue(Envelope $envelope, array $artifacts, ?CarbonImmutable $now = null): array
    {
        $expiresAt = ($now ?? CarbonImmutable::now())->addMinutes(self::TTL_MINUTES);

        $links = array_map(fn (LocatedArtifact $artifact): array => [
            'kind' => $artifact->kind,
            'artifact_id' => $artifact->id,
            'document_position' => $artifact->documentPosition,
            'filename' => $artifact->filename,
            'content_type' => $artifact->contentType,
            'sha256' => $artifact->sha256,
            'bytes' => $artifact->bytes,
            'url' => $this->url($envelope, $artifact->id, $expiresAt),
        ], $artifacts);

        // Built on demand, so it has no digest or size until it is downloaded.
        $links[] = [
            'kind' => 'evidence_bundle',
            'artifact_id' => null,
            'document_position' => null,
            'filename' => self::evidenceBundleFilename($envelope),
            'content_type' => 'application/zip',
            'sha256' => null,
            'bytes' => null,
            'url' => $this->url($envelope, self::EVIDENCE_BUNDLE, $expiresAt),
        ];

        return [
            'expires_at' => $expiresAt->toIso8601String(),
            'links' => $links,
        ];
    }

    /** The name the evidence bundle downloads under, wherever it is served from. */
    public static function evidenceBundleFilename(Envelope $envelope): string
    {
        return sprintf(
            '%s-evidence-%s.zip',
            Str::slug(Str::limit((string) $envelope->title, 80, '')) ?: 'agreement',
            $envelope->public_id,
        );
    }

    private function url(Envelope $envelope, string $artifact, CarbonImmutable $expiresAt): string
    {
        return URL::temporarySignedRoute(self::ROUTE, $expiresAt, [
            'envelope' => $envelope->public_id,
            'artifact' => $artifact,
        ]);
    }
}

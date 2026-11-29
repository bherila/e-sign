<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branding;

use App\Domain\Identity\Branding\LogoStore;
use App\Domain\Identity\Branding\WorkspaceBranding;
use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /branding/logos/{sha256}.{extension} — a workspace logo, streamed through the app.
 *
 * No session: a logo is shown on guest signing pages and is not secret. The URL is the digest
 * of the stored bytes, so it says nothing about which workspace owns it, names nothing that
 * can be enumerated, and can be cached forever. A digest no current branding row names is a
 * 404 whether the bytes are still on the disk or not.
 */
class LogoController extends Controller
{
    public function __construct(private readonly LogoStore $logos) {}

    public function show(string $sha256, string $extension): Response
    {
        $branding = WorkspaceBranding::query()->where('logo_sha256', $sha256)->first();

        if (! $branding instanceof WorkspaceBranding
            || ! $branding->hasLogo()
            || (LogoStore::MIME_TYPES[(string) $branding->logo_mime_type] ?? null) !== $extension) {
            abort(404);
        }

        $stream = $this->logos->readStream((string) $branding->logo_storage_key);

        if ($stream === null) {
            abort(404);
        }

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => (string) $branding->logo_mime_type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }
}

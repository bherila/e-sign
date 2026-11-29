<?php

declare(strict_types=1);

namespace App\Domain\Identity\Branding;

use App\Domain\Identity\Models\Workspace;
use App\Http\Controllers\Branding\LogoController;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;

/**
 * Workspace logos: checked, re-encoded, stored on the private documents disk, streamed back.
 *
 * **Re-encoded, not kept.** A logo is decoded and written out again as a fresh PNG or JPEG.
 * That drops metadata (a phone photo's location, an editor's comments) and anything a crafted
 * file carried alongside the image, so what every recipient's browser and mail client is
 * handed is an image this service produced. Agreements are retained byte-for-byte; a logo is
 * presentation, and nothing about it is evidence.
 *
 * **PNG and JPEG only.** SVG can carry script and is not rendered by most mail clients; GIF and
 * WebP add nothing a logo needs. The type is decided from the bytes, never the file name.
 *
 * **Dimensions are read before decoding.** The header says how large the decoded bitmap would
 * be, so an image that would decompress to a huge bitmap is refused before any memory is spent
 * on it.
 *
 * **Content-addressed and never presigned.** The key carries the digest of the stored bytes,
 * and the bytes are streamed through {@see LogoController}
 * (docs/BLOB_STORAGE.md). A logo is not secret, so that route needs no session; the digest in
 * its URL makes a cached copy safe to keep forever.
 */
final readonly class LogoStore
{
    public const MIME_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    public function __construct(private FilesystemManager $filesystems) {}

    public static function urlFor(string $sha256, string $mimeType): string
    {
        return route('branding.logo', [
            'sha256' => $sha256,
            'extension' => self::MIME_TYPES[$mimeType] ?? 'png',
        ]);
    }

    /**
     * Check, re-encode and store a logo for a workspace.
     *
     * @return array{storage_key: string, sha256: string, mime_type: string, width: int, height: int}
     *
     * @throws LogoRejected With a message a person can act on.
     */
    public function store(Workspace $workspace, string $bytes): array
    {
        $maxBytes = (int) config('esign.branding.logo_max_bytes', 524_288);

        if ($bytes === '') {
            throw new LogoRejected('The file is empty.');
        }

        if (strlen($bytes) > $maxBytes) {
            throw new LogoRejected(sprintf('The logo is larger than %d KB. Export a smaller PNG or JPEG.', intdiv($maxBytes, 1024)));
        }

        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;

        if (! is_array($info) || ! is_string($mime) || ! isset(self::MIME_TYPES[$mime])) {
            throw new LogoRejected('A logo must be a PNG or JPEG image.');
        }

        [$width, $height] = [(int) $info[0], (int) $info[1]];
        $maxWidth = (int) config('esign.branding.logo_max_width', 2000);
        $maxHeight = (int) config('esign.branding.logo_max_height', 1000);

        if ($width < 1 || $height < 1) {
            throw new LogoRejected('The image has no size.');
        }

        if ($width > $maxWidth || $height > $maxHeight) {
            throw new LogoRejected(sprintf(
                'The logo is %d×%d pixels. Use one no larger than %d×%d.',
                $width,
                $height,
                $maxWidth,
                $maxHeight,
            ));
        }

        $encoded = $this->reencode($bytes, $mime);
        $sha256 = hash('sha256', $encoded);
        $key = sprintf('branding/%s/%s.%s', $workspace->public_id, $sha256, self::MIME_TYPES[$mime]);

        $disk = $this->disk();

        if ($disk->put($key, $encoded) === false || ! hash_equals($sha256, hash('sha256', (string) $disk->get($key)))) {
            throw new RuntimeException("The logo could not be stored at {$key}; nothing was changed.");
        }

        return [
            'storage_key' => $key,
            'sha256' => $sha256,
            'mime_type' => $mime,
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * The stored bytes, for embedding in a PDF or a message. Null when they are gone.
     */
    public function read(string $storageKey): ?string
    {
        try {
            $bytes = $this->disk()->get($storageKey);
        } catch (\Throwable) {
            return null;
        }

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * @return resource|null
     */
    public function readStream(string $storageKey)
    {
        try {
            $stream = $this->disk()->readStream($storageKey);
        } catch (\Throwable) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    public function delete(string $storageKey): void
    {
        try {
            $this->disk()->delete($storageKey);
        } catch (\Throwable) {
            // A logo left behind is a few kilobytes nobody can reach once no row names it.
        }
    }

    private function reencode(string $bytes, string $mime): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new RuntimeException('The GD extension is required to accept logo uploads.');
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw new LogoRejected('The image could not be read. Export it again as a PNG or JPEG.');
        }

        ob_start();

        try {
            if ($mime === 'image/png') {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                imagepng($image, null, 9);
            } else {
                imagejpeg($image, null, 90);
            }

            $encoded = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            imagedestroy($image);
        }

        if ($encoded === '') {
            throw new RuntimeException('Re-encoding the logo produced no bytes.');
        }

        return $encoded;
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->disk((string) config('esign.documents.disk', 'documents'));
    }
}

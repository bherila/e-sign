<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;

/**
 * A private directory the evidence export stages its members in, one file per member.
 *
 * An export is the one operation whose size is the sum of every artifact plus every original
 * upload, and a document set multiplies that: a combined executed PDF, one executed PDF per
 * member, and each member's original and reviewed revision. Holding every member's bytes at
 * once would make the export's memory the size of the export. Instead each member is copied
 * from its storage stream into its own file here in fixed-size chunks, hashed as it is copied,
 * and only the path, digest and length are kept. The archive is then built from the files.
 *
 * The directory is created `0700` and every file in it `0600`, because the files are copies of
 * signed documents. {@see cleanUp()} removes every file and the directory; the exporter calls it
 * in a `finally`, after the archive has been closed (the archive reads its members from these
 * files when it is closed, not when they are added).
 */
final class ExportStaging
{
    /** Copied in 512 KB chunks, the same size the document store reads back in. */
    public const CHUNK_BYTES = 524_288;

    private string $directory;

    /** @var list<string> */
    private array $files = [];

    private function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /**
     * @throws FinalizationException When the private directory cannot be created.
     */
    public static function create(): self
    {
        $base = self::workingDirectory();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $directory = $base.DIRECTORY_SEPARATOR.'esign-export-'.bin2hex(random_bytes(12));

            if (@mkdir($directory, 0700)) {
                // mkdir() applies the umask; the mode must not depend on it.
                @chmod($directory, 0700);

                return new self($directory);
            }
        }

        throw new FinalizationException('A private staging directory for the evidence export could not be created.');
    }

    /**
     * The directory exports work in: `esign.finalization.export_working_directory`, or the
     * system temporary directory when that is unset. Staging directories and the export's ZIP
     * are both created here, and both are removed when the export is done.
     */
    public static function workingDirectory(): string
    {
        $configured = config('esign.finalization.export_working_directory');
        $base = is_string($configured) && $configured !== '' ? $configured : sys_get_temp_dir();

        return rtrim($base, DIRECTORY_SEPARATOR);
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Copy a stream into a new staged file, hashing it on the way. The stream is closed.
     *
     * @param  resource  $stream
     *
     * @throws FinalizationException When the stream or the staged file fails part way through.
     */
    public function fromStream($stream): StagedMember
    {
        try {
            [$path, $file] = $this->open();

            try {
                $context = hash_init('sha256');
                $bytes = 0;

                while (! feof($stream)) {
                    $chunk = fread($stream, self::CHUNK_BYTES);

                    if ($chunk === false) {
                        throw new FinalizationException(
                            'A file read for the evidence export failed part way through.',
                        );
                    }

                    if ($chunk === '') {
                        continue;
                    }

                    $this->writeAll($file, $chunk);
                    hash_update($context, $chunk);
                    $bytes += strlen($chunk);
                }

                return new StagedMember($path, hash_final($context), $bytes);
            } finally {
                fclose($file);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Stage bytes that only ever exist as a string (generated, not stored). The caller drops
     * its own reference afterwards; only the path and digest are kept.
     *
     * @throws FinalizationException When the staged file cannot be written.
     */
    public function fromString(string $bytes): StagedMember
    {
        [$path, $file] = $this->open();

        try {
            $this->writeAll($file, $bytes);
        } finally {
            fclose($file);
        }

        return new StagedMember($path, hash('sha256', $bytes), strlen($bytes));
    }

    /** Remove every staged file and the directory. Safe to call more than once. */
    public function cleanUp(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        $this->files = [];

        if (is_dir($this->directory)) {
            @rmdir($this->directory);
        }
    }

    /**
     * @return array{0: string, 1: resource}
     */
    private function open(): array
    {
        // tempnam() creates the file 0600 and never reuses a name.
        $path = tempnam($this->directory, 'member-');

        if ($path === false || realpath(dirname($path)) !== realpath($this->directory)) {
            if (is_string($path)) {
                @unlink($path);
            }

            throw new FinalizationException('A staging file for the evidence export could not be created.');
        }

        $this->files[] = $path;
        @chmod($path, 0600);

        $file = fopen($path, 'wb');

        if ($file === false) {
            throw new FinalizationException('A staging file for the evidence export could not be opened.');
        }

        return [$path, $file];
    }

    /**
     * @param  resource  $file
     */
    private function writeAll($file, string $bytes): void
    {
        $length = strlen($bytes);
        $written = 0;

        while ($written < $length) {
            $result = fwrite($file, $written === 0 ? $bytes : substr($bytes, $written));

            if ($result === false || $result === 0) {
                throw new FinalizationException(
                    'A staging file for the evidence export could not be written (is the temporary '
                    .'directory full?).',
                );
            }

            $written += $result;
        }
    }
}

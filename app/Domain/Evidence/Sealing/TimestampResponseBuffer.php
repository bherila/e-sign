<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Sealing;

use CurlHandle;

/** A short write tells cURL to stop. Never parse a partial timestamp response. */
final class TimestampResponseBuffer
{
    public const int MAX_BYTES = 1_048_576;

    private string $body = '';

    public function write(CurlHandle $handle, string $chunk): int
    {
        if (strlen($chunk) > self::MAX_BYTES - strlen($this->body)) {
            return 0;
        }

        $this->body .= $chunk;

        return strlen($chunk);
    }

    public function body(): string
    {
        return $this->body;
    }
}

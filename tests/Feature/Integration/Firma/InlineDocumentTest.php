<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Firma;

use App\Domain\Integration\Firma\FirmaException;
use App\Domain\Integration\Firma\FirmaProfile;
use App\Domain\Integration\Firma\InlineDocument;
use PHPUnit\Framework\TestCase;

final class InlineDocumentTest extends TestCase
{
    public function test_a_full_size_data_url_is_accepted(): void
    {
        $bytes = str_repeat('x', FirmaProfile::MAX_INLINE_DOCUMENT_BYTES);
        self::assertSame($bytes, InlineDocument::decode('data:application/pdf;base64,'.base64_encode($bytes)));
    }

    public function test_raw_length_is_checked_before_whitespace_is_trimmed(): void
    {
        $this->expectException(FirmaException::class);
        $this->expectExceptionMessage('encoded size limit');
        InlineDocument::decode(str_repeat(' ', 4 * intdiv(FirmaProfile::MAX_INLINE_DOCUMENT_BYTES, 3) + 29));
    }

    public function test_the_data_url_allowance_does_not_raise_the_decoded_limit(): void
    {
        $this->expectException(FirmaException::class);
        $this->expectExceptionMessage('decodes to');
        InlineDocument::decode(base64_encode(str_repeat('x', FirmaProfile::MAX_INLINE_DOCUMENT_BYTES + 1)));
    }
}

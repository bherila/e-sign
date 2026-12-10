<?php

declare(strict_types=1);

namespace Tests\Support\Capacity;

use InvalidArgumentException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\Fixtures\Pdf\PdfFixtureWriter;
use Tests\Fixtures\Pdf\SyntheticTrueTypeFont;

require_once dirname(__DIR__, 2).'/Fixtures/pdf/PdfFixtureWriter.php';
require_once dirname(__DIR__, 2).'/Fixtures/pdf/SyntheticTrueTypeFont.php';

/**
 * Deterministic synthetic PDFs of a chosen page count and size, for the finalization capacity
 * harness (issue #280, docs/operations/capacity.md).
 *
 * Generated, never committed: a 32 MiB binary nobody can review would be exactly the kind of
 * fixture AGENTS.md rules out, and the generator keeps the shape of every workload in source.
 * The same seed, page count, size and variant give the same bytes on every run, so a manifest
 * can record the digest and a later run can say it measured the same document.
 *
 * The size is made of content a real assembly keeps, never of padding appended after the
 * document: every byte is in a page's content stream, an embedded font program, or an image
 * XObject a page draws. Two variants exist, because the two ways a document reaches the size
 * ceiling stress the engine differently:
 *
 * - `image`: one incompressible RGB image per page (seeded noise, Flate-encoded), the shape of
 *   a scanned agreement. Decoded size is about the encoded size.
 * - `text`: dense text in uncompressed content streams, drawn in Courier and in embedded
 *   synthetic TrueType fonts (one new font program every few pages), the shape of a long
 *   typeset agreement with its fonts embedded.
 *
 * Every page names its document and page number, so no two pages of a set are identical and
 * nothing can be shared between members by the engine.
 *
 * All content is synthetic (AGENTS.md).
 */
final class SyntheticCapacityPdf
{
    public const VARIANT_IMAGE = 'image';

    public const VARIANT_TEXT = 'text';

    /** US Letter, upright: the geometry the signature fields are placed on. */
    private const LETTER = [0.0, 0.0, 612.0, 792.0];

    /** Bytes a page costs beyond its payload: its dictionary, xref entry and the visible label. */
    private const PAGE_OVERHEAD_BYTES = 900;

    /** Bytes of fixed document structure, the catalog, the page tree and the base fonts. */
    private const DOCUMENT_OVERHEAD_BYTES = 4_096;

    /** Pixels per image row; height is chosen to hit the per-page byte budget. */
    private const IMAGE_WIDTH = 256;

    /** In the text variant, a new embedded font program every this many pages. */
    private const PAGES_PER_FONT = 10;

    /** Glyphs in each embedded font program; every glyph is drawn somewhere. */
    private const FONT_GLYPHS = 1_500;

    /**
     * @param  string  $seed  Any string; the same seed gives the same document.
     * @param  int  $pages  At least 1.
     * @param  int  $targetBytes  The size to aim for. The result lands just under it (within a
     *                            fraction of a percent), never over, so a target at a ceiling
     *                            stays admissible.
     * @param  string  $variant  {@see self::VARIANT_IMAGE} or {@see self::VARIANT_TEXT}.
     */
    public static function build(string $seed, int $pages, int $targetBytes, string $variant = self::VARIANT_IMAGE): string
    {
        if ($pages < 1) {
            throw new InvalidArgumentException('A synthetic document has at least one page.');
        }

        if (! in_array($variant, [self::VARIANT_IMAGE, self::VARIANT_TEXT], true)) {
            throw new InvalidArgumentException('Unknown synthetic document variant "'.$variant.'".');
        }

        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'esign-capacity:'.$seed, true)));
        $perPage = max(0, intdiv($targetBytes - self::DOCUMENT_OVERHEAD_BYTES, $pages) - self::PAGE_OVERHEAD_BYTES);

        $bytes = $variant === self::VARIANT_IMAGE
            ? self::imageDocument($seed, $pages, $perPage, $random)
            : self::textDocument($seed, $pages, $perPage, $random);

        if (strlen($bytes) > $targetBytes) {
            throw new InvalidArgumentException(sprintf(
                'The synthetic document came out at %d bytes, over its %d-byte target; raise the target or lower the page count.',
                strlen($bytes),
                $targetBytes,
            ));
        }

        return $bytes;
    }

    private static function imageDocument(string $seed, int $pages, int $perPage, Randomizer $random): string
    {
        $writer = new PdfFixtureWriter;
        $courier = $writer->add(self::courier());
        $rowBytes = self::IMAGE_WIDTH * 3;
        // Flate adds about 0.03% plus a few bytes to incompressible input: leave room for it.
        $height = max(1, intdiv((int) ($perPage * 0.995), $rowBytes));
        $specs = [];

        for ($page = 1; $page <= $pages; $page++) {
            $image = $writer->addStream(
                sprintf(
                    '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB'
                    .' /BitsPerComponent 8 /Filter /FlateDecode >>',
                    self::IMAGE_WIDTH,
                    $height,
                ),
                (string) gzcompress($random->getBytes($rowBytes * $height), 1),
            );

            $specs[] = [
                'resources' => '<< /Font << /F1 '.$courier.' 0 R >> /XObject << /Im1 '.$image.' 0 R >> >>',
                'content' => "q\n540 0 0 600 36 120 cm\n/Im1 Do\nQ\n".self::label($seed, $page, $pages),
            ];
        }

        return self::finish($writer, $specs);
    }

    private static function textDocument(string $seed, int $pages, int $perPage, Randomizer $random): string
    {
        $writer = new PdfFixtureWriter;
        $courier = $writer->add(self::courier());
        $fonts = [];
        $fontCount = intdiv($pages - 1, self::PAGES_PER_FONT) + 1;

        for ($index = 0; $index < $fontCount; $index++) {
            $fonts[$index] = self::embeddedFont($writer, $seed, $index);
        }

        $fontBytes = $fontCount * $fonts[0]['bytes'];
        $textPerPage = max(256, $perPage - intdiv($fontBytes, $pages));
        $specs = [];

        for ($page = 1; $page <= $pages; $page++) {
            $font = $fonts[intdiv($page - 1, self::PAGES_PER_FONT)];
            $content = self::label($seed, $page, $pages);
            $line = 0;

            // Alternate Courier prose and runs in the embedded font until the page's budget is
            // spent. Lines wrap round the page so every glyph lands somewhere visible.
            while (strlen($content) < $textPerPage) {
                $y = 740 - (($line % 60) * 11);
                $content .= $line % 2 === 0
                    ? sprintf("BT\n/F1 9 Tf\n36 %d Td\n(%s) Tj\nET\n", $y, self::words($random, 90))
                    : sprintf("BT\n/F2 9 Tf\n36 %d Td\n<%s> Tj\nET\n", $y, self::glyphRun($random, 60));
                $line++;
            }

            $specs[] = [
                'resources' => '<< /Font << /F1 '.$courier.' 0 R /F2 '.$font['object'].' 0 R >> >>',
                'content' => $content,
            ];
        }

        return self::finish($writer, $specs);
    }

    /**
     * A Type0 font with an embedded synthetic TrueType program of its own, unique to this
     * document and index, so the engine cannot share one program between fonts or documents.
     *
     * @return array{object: int, bytes: int}
     */
    private static function embeddedFont(PdfFixtureWriter $writer, string $seed, int $index): array
    {
        // A different contiguous block of code points per font, so each program's cmap differs.
        $start = 0x4E00 + (crc32($seed.'/'.$index) % 0x4000);
        $codePoints = range($start, $start + self::FONT_GLYPHS - 1);
        $font = new SyntheticTrueTypeFont($codePoints);
        $program = $font->build();
        $name = sprintf('ESGN%02d+ESignCapacity%s', $index % 100, substr(hash('sha256', $seed.'/'.$index), 0, 8));

        $cmap = self::toUnicode($font->codeToGlyph());
        $fontFile = $writer->addStream('<< /Length1 '.strlen($program).' >>', $program);
        $toUnicode = $writer->addStream('<< >>', $cmap);
        $descriptor = $writer->add(sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags 4 /FontBBox [50 %d 550 %d]'
            .' /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight 700 /StemV 80 /FontFile2 %d 0 R >>',
            $name,
            SyntheticTrueTypeFont::DESCENT,
            SyntheticTrueTypeFont::ASCENT,
            SyntheticTrueTypeFont::ASCENT,
            SyntheticTrueTypeFont::DESCENT,
            $fontFile,
        ));
        $cid = $writer->add(sprintf(
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s'
            .' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
            .' /FontDescriptor %d 0 R /DW %d /CIDToGIDMap /Identity >>',
            $name,
            $descriptor,
            SyntheticTrueTypeFont::ADVANCE_WIDTH,
        ));
        $type0 = $writer->add(sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H'
            .' /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $name,
            $cid,
            $toUnicode,
        ));

        // The two streams, plus the three small dictionaries and their cross-reference entries.
        return ['object' => $type0, 'bytes' => strlen($program) + strlen($cmap) + 1_024];
    }

    /** @param  array<int, int>  $codeToGlyph */
    private static function toUnicode(array $codeToGlyph): string
    {
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            ."/CMapName /Identity-H def\n/CMapType 2 def\n"
            ."/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            ."1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";

        // At most 100 entries per bfchar block (PDF 32000-1 9.10.3).
        foreach (array_chunk($codeToGlyph, 100, true) as $chunk) {
            $cmap .= count($chunk)." beginbfchar\n";

            foreach ($chunk as $codePoint => $glyphId) {
                $cmap .= sprintf("<%04X> <%04X>\n", $glyphId, $codePoint);
            }

            $cmap .= "endbfchar\n";
        }

        return $cmap."endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }

    private static function glyphRun(Randomizer $random, int $glyphs): string
    {
        $run = '';

        for ($i = 0; $i < $glyphs; $i++) {
            $run .= sprintf('%04X', $random->getInt(1, self::FONT_GLYPHS));
        }

        return $run;
    }

    private static function words(Randomizer $random, int $length): string
    {
        $text = '';

        while (strlen($text) < $length) {
            $text .= $random->getBytesFromString('abcdefghijklmnopqrstuvwxyz', $random->getInt(2, 9)).' ';
        }

        return rtrim(substr($text, 0, $length));
    }

    /** What makes every page of every document distinct and legible. */
    private static function label(string $seed, int $page, int $pages): string
    {
        $text = sprintf('Synthetic capacity document %s, page %d of %d', $seed, $page, $pages);

        return sprintf("BT\n/F1 10 Tf\n36 770 Td\n(%s) Tj\nET\n", strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
    }

    private static function courier(): string
    {
        return '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding'
            .' /FirstChar 32 /LastChar 126 /Widths ['.trim(str_repeat('600 ', 95)).'] >>';
    }

    /**
     * @param  list<array{resources: string, content: string}>  $specs
     */
    private static function finish(PdfFixtureWriter $writer, array $specs): string
    {
        $pagesObject = $writer->reserve();
        $box = implode(' ', array_map(static fn (float $v): string => sprintf('%.4F', $v), self::LETTER));
        $kids = [];

        foreach ($specs as $spec) {
            $content = $writer->addStream('<< >>', $spec['content']);
            $kids[] = $writer->add(sprintf(
                '<< /Type /Page /Parent %d 0 R /MediaBox [%s] /CropBox [%s] /Rotate 0 /Resources %s /Contents %d 0 R >>',
                $pagesObject,
                $box,
                $box,
                $spec['resources'],
                $content,
            ));
        }

        $writer->put($pagesObject, sprintf(
            '<< /Type /Pages /Kids [%s] /Count %d >>',
            implode(' ', array_map(static fn (int $kid): string => $kid.' 0 R', $kids)),
            count($kids),
        ));

        return $writer->build($writer->add('<< /Type /Catalog /Pages '.$pagesObject.' 0 R >>'));
    }
}

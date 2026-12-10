<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Sealing;

use App\Domain\Evidence\Sealing\Exceptions\SealFailedException;

/**
 * A digest of the evidence record, written into a PDF before it is sealed, so that the seal
 * commits to the evidence and not only the evidence to the seal.
 *
 * It is carried as three properties of one `rdf:Description` in the document-level XMP
 * metadata stream (the catalog's `/Metadata`), in a namespace of its own:
 *
 * ```
 * <rdf:Description rdf:about="" xmlns:esignSeal="https://github.com/bherila/e-sign/ns/seal-binding/1/">
 * <esignSeal:Encoding>esign.seal-binding.v1</esignSeal:Encoding>
 * <esignSeal:DigestAlgorithm>sha256</esignSeal:DigestAlgorithm>
 * <esignSeal:EvidenceDigest>…64 hex…</esignSeal:EvidenceDigest>
 * </rdf:Description>
 * ```
 *
 * XMP is metadata every PDF reader and validator already tolerates, the stream is written
 * uncompressed, and it sits in the body of the file, which the signature's `/ByteRange` covers
 * byte for byte. Nothing about the signature itself changes: the CMS, the byte range and the
 * sub-filter are tc-lib-pdf's, exactly as before. What the digest is *of* is the caller's
 * business (`App\Domain\Evidence\Finalization\EvidenceSealBinding`); this class only writes it
 * and reads it back.
 *
 * Reading back is deliberately strict. A binding counts only when exactly one is present in
 * the file and it lies wholly inside the byte range the artifact validator verified the CMS
 * over, so neither an incremental update appended after sealing nor a second copy elsewhere in
 * the file can supply or shadow it. This class never reads a /ByteRange itself.
 */
final readonly class EvidenceBinding
{
    /** The XMP namespace of the three properties. Never changes for this encoding. */
    public const XMP_NAMESPACE = 'https://github.com/bherila/e-sign/ns/seal-binding/1/';

    public const XMP_PREFIX = 'esignSeal';

    public const ALGORITHM = 'sha256';

    public function __construct(
        public string $encoding,
        public string $algorithm,
        public string $digest,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9.\-]*$/D', $encoding) !== 1
            || preg_match('/^[a-z0-9\-]+$/D', $algorithm) !== 1
            || preg_match('/^[0-9a-f]{64,128}$/D', $digest) !== 1) {
            throw new SealFailedException('An evidence binding needs an encoding name, an algorithm name and a lowercase hex digest.');
        }
    }

    /** The XMP fragment, inserted as a child of `rdf:RDF`. */
    public function xmp(): string
    {
        $p = self::XMP_PREFIX;

        return '<rdf:Description rdf:about="" xmlns:'.$p.'="'.self::XMP_NAMESPACE.'">'."\n"
            .'<'.$p.':Encoding>'.$this->encoding.'</'.$p.':Encoding>'."\n"
            .'<'.$p.':DigestAlgorithm>'.$this->algorithm.'</'.$p.':DigestAlgorithm>'."\n"
            .'<'.$p.':EvidenceDigest>'.$this->digest.'</'.$p.':EvidenceDigest>'."\n"
            .'</rdf:Description>';
    }

    public function equals(self $other): bool
    {
        return $this->encoding === $other->encoding
            && $this->algorithm === $other->algorithm
            && hash_equals($this->digest, $other->digest);
    }

    /**
     * The binding a sealed PDF carries inside its signed byte range, or null when it carries none.
     *
     * The byte range is not read here. It is the one `$report` established and verified the CMS
     * over ({@see TcLibPdfArtifactValidator}, cryptography delegated to tc-lib-pdf-sign), so a
     * binding counts only when it lies inside bytes that signature actually covers, and only
     * when the report is valid: a range that leaves part of the file unsigned, or whose CMS did
     * not verify, vouches for nothing.
     *
     * @throws SealFailedException When the file carries more than one binding, or one that is
     *                             not inside the verified signed range, or one that cannot be read.
     */
    public static function readSigned(string $pdf, ValidationReport $report): ?self
    {
        $occurrences = substr_count($pdf, self::XMP_NAMESPACE);

        if ($occurrences === 0) {
            return null;
        }

        if ($occurrences > 1) {
            throw new SealFailedException('The sealed PDF carries more than one evidence binding.');
        }

        $p = self::XMP_PREFIX;
        $pattern = '#<rdf:Description rdf:about="" xmlns:'.$p.'="'.preg_quote(self::XMP_NAMESPACE, '#').'">\s*'
            .'<'.$p.':Encoding>([^<]*)</'.$p.':Encoding>\s*'
            .'<'.$p.':DigestAlgorithm>([^<]*)</'.$p.':DigestAlgorithm>\s*'
            .'<'.$p.':EvidenceDigest>([^<]*)</'.$p.':EvidenceDigest>\s*'
            .'</rdf:Description>#';

        if (preg_match($pattern, $pdf, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw new SealFailedException('The sealed PDF names the evidence binding namespace but carries no readable binding.');
        }

        $start = $match[0][1];

        if (! $report->signedRangeContains($start, $start + strlen($match[0][0]))) {
            throw new SealFailedException(
                'The evidence binding in the sealed PDF does not lie inside a signature /ByteRange whose CMS '
                .'verified over the whole file.'
            );
        }

        return new self($match[1][0], $match[2][0], $match[3][0]);
    }
}

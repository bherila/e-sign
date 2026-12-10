<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Sealing;

use App\Domain\Evidence\Sealing\Exceptions\SealFailedException;
use App\Domain\Evidence\Sealing\Exceptions\SealingException;
use Closure;
use OpenSSLCertificate;

/**
 * A detached CMS (PKCS #7) signature by the service seal over an evidence export's manifest.
 *
 * ## Which key, and from where
 *
 * The same `config('esign.seal')` material {@see TcLibPdfSealer} seals executed PDFs with, read
 * through the same {@see SealMaterial} gate, so an expired, mismatched or absent key is refused
 * here exactly as it is there. That is always the key that is active **now**: a manifest is
 * written at export time, and after a rotation the private half of the key that sealed an old
 * agreement may already be gone. The export therefore names two keys that can differ — the one
 * that sealed the executed PDF (recorded on the artifact) and the one that signed the manifest
 * (recorded in the manifest's `manifest_seal`).
 *
 * ## Why `openssl_cms_sign()` and not the PDF engine
 *
 * tc-lib-pdf builds a PAdES signature over a PDF's byte range; it does not sign arbitrary
 * bytes. OpenSSL's CMS signer does, from the same PEM key and certificate the application
 * already reads and checks, so no second key or key source exists. The signature is detached
 * and binary (no MIME canonicalisation): it covers the manifest's bytes exactly as they sit in
 * the archive. The signer certificate and any configured chain travel inside the CMS. The
 * message digest is OpenSSL's default for the key (SHA-256 for the keys this application
 * accepts); `openssl_cms_sign()` has no parameter to choose it.
 *
 * Only the content and the signature touch the filesystem (OpenSSL's CMS functions take file
 * names), plus the public chain when there is one. The private key is handed to OpenSSL as an
 * in-memory PEM and is never written anywhere.
 */
final class ManifestSealer
{
    /** @var Closure(): SealMaterial */
    private readonly Closure $material;

    /**
     * @param  Closure(): SealMaterial  $material  Resolved on use, as for the PDF sealer.
     */
    public function __construct(Closure $material)
    {
        $this->material = $material;
    }

    /**
     * The certificate a manifest would be signed under now: the active seal key's.
     *
     * @throws SealingException When no usable seal material is configured. The message says
     *                          why and never names a filesystem path.
     */
    public function identity(): SealCertificate
    {
        $material = ($this->material)();

        return SealCertificate::fromPem($material->keyId, $material->certificatePem(), $material->chainPem());
    }

    /**
     * Sign the exact bytes given, as a detached DER CMS signature.
     *
     * The signature is read back and verified before it is returned, the way a sealed PDF is
     * validated before publication: an export must not claim a seal that does not verify.
     *
     * @param  string  $expectedFingerprint  The certificate {@see identity()} returned and the
     *                                       manifest already names. Refused if the configured
     *                                       material is no longer that certificate.
     *
     * @throws SealingException
     */
    public function sign(string $content, string $expectedFingerprint): string
    {
        $material = ($this->material)();

        if (! hash_equals(strtolower($expectedFingerprint), $material->certificateFingerprint)) {
            throw new SealFailedException(
                'The seal key changed while the export manifest was being written, so the manifest would '
                .'name a different certificate from the one that signed it.'
            );
        }

        $directory = sys_get_temp_dir();
        $input = self::temporaryFile($directory, $content);
        $output = self::temporaryFile($directory, '');
        $chain = $material->chainPem() === '' ? null : self::temporaryFile($directory, $material->chainPem());

        try {
            $signed = @openssl_cms_sign(
                $input,
                $output,
                $material->certificatePem(),
                $material->privateKeyPem(),
                null,
                OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY,
                OPENSSL_ENCODING_DER,
                $chain,
            );

            $signature = $signed ? file_get_contents($output) : false;
        } finally {
            foreach ([$input, $output, $chain] as $path) {
                if ($path !== null) {
                    @unlink($path);
                }
            }
        }

        if (! is_string($signature) || $signature === '') {
            self::clearOpenSslErrorQueue();

            throw new SealFailedException('The export manifest could not be signed with the service seal.');
        }

        if (self::signerFingerprint($content, $signature) !== $material->certificateFingerprint) {
            throw new SealFailedException(
                'The export manifest signature did not verify against the seal certificate when read back.'
            );
        }

        return $signature;
    }

    /**
     * The SHA-256 fingerprint of the certificate that signed `$content`, or null when the
     * signature does not verify over exactly these bytes.
     *
     * Checks the CMS signature only, not a path to any trust anchor: whether to trust the seal
     * certificate is the relying party's decision, as it is for the PDF seal.
     */
    public static function signerFingerprint(string $content, string $signature): ?string
    {
        $directory = sys_get_temp_dir();
        $input = self::temporaryFile($directory, $content);
        $detached = self::temporaryFile($directory, $signature);
        $signers = self::temporaryFile($directory, '');

        try {
            $verified = @openssl_cms_verify(
                $input,
                OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY,
                $signers,
                [],
                null,
                null,
                null,
                $detached,
                OPENSSL_ENCODING_DER,
            );

            $pem = $verified === true ? file_get_contents($signers) : false;
        } finally {
            @unlink($input);
            @unlink($detached);
            @unlink($signers);
        }

        if (! is_string($pem)) {
            self::clearOpenSslErrorQueue();

            return null;
        }

        $certificate = @openssl_x509_read($pem);

        if (! $certificate instanceof OpenSSLCertificate) {
            self::clearOpenSslErrorQueue();

            return null;
        }

        $fingerprint = @openssl_x509_fingerprint($certificate, 'sha256');

        return is_string($fingerprint) ? strtolower($fingerprint) : null;
    }

    /**
     * @throws SealFailedException
     */
    private static function temporaryFile(string $directory, string $contents): string
    {
        $path = tempnam($directory, 'esign-manifest-');

        if ($path === false || file_put_contents($path, $contents) === false) {
            if ($path !== false) {
                @unlink($path);
            }

            throw new SealFailedException('A temporary file for signing the export manifest could not be written.');
        }

        return $path;
    }

    /** Drain OpenSSL's error queue so a deliberate failure is not reported against the next call. */
    private static function clearOpenSslErrorQueue(): void
    {
        while (openssl_error_string() !== false) {
            // Discarded on purpose.
        }
    }
}

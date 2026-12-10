<?php

declare(strict_types=1);

/*
 * Offline verifier for an e-sign evidence export.
 *
 * Takes the ZIP that App\Domain\Evidence\Finalization\EvidenceExporter writes (or a directory
 * it was extracted into) and recomputes, from the files in it alone, every digest that can be
 * recomputed without the service's database:
 *
 *   - each member file's SHA-256 and size against manifest.json, and that nothing unlisted
 *     was added;
 *   - the manifest seal: manifest.json.p7s is a detached CMS signature over the exact bytes of
 *     manifest.json, and its signing certificate is the one manifest_seal records. The
 *     signature alone is checked, not a path from that certificate to any trust anchor. An
 *     export without the signature is reported NOT-SEALED with the reason the manifest gives;
 *   - each published artifact's digest in evidence.json against the file in the export, and
 *     the bundled seal certificate's DER fingerprint against the one the evidence records;
 *   - the document digest (one reviewed revision) or the esign.document_set.v1 set digest;
 *   - the field-schema and material-values digests, from the canonical JSON that
 *     esign.evidence.v2 carries, and every material field's own value digest;
 *   - the attestation chain: every link (prev_attestation_sha256), that every acceptance binds
 *     the document, schema and material digests above, and every esign.attestation.v2 digest
 *     in full;
 *   - that the flat digest_index repeats exactly the digests recorded elsewhere.
 *
 * Each check prints PASS, FAIL, NOT-RECOMPUTABLE or NOT-SEALED with the reason.
 * NOT-RECOMPUTABLE is not a failure: it names evidence that needs records only the service
 * holds (an esign.attestation.v1 digest hashes the raw session reference and client evidence;
 * a signature image's digest needs the image) or a file this export does not contain.
 * NOT-SEALED is not a failure either, but it is not reassurance: it means nothing in the export
 * detects a consistent rewrite of the manifest and the files it lists.
 *
 * --require-sealed makes the manifest seal mandatory: unless manifest-seal is PASS, a
 * `require-sealed` check FAILs and the run exits 2. That turns NOT-SEALED (no signature, a
 * manifest that says sealed:false, or a manifest with its seal block removed, which is also what
 * an export looks like after someone strips the signature and edits the manifest to match) and
 * NOT-RECOMPUTABLE (no openssl extension to check the signature with) into failures. Use it for an
 * export from a deployment that seals. Without the flag nothing changes.
 *
 * What a clean run means, and what it does not: the export is internally consistent and, when
 * the manifest seal passes, has not been altered since it was signed by anyone without the
 * service seal key. It is not an independent witness — the service that wrote and signed it
 * could have written and signed a different, equally consistent record — and it does not
 * validate the PDF seal; validate executed-agreement.pdf with a PDF signature validator for
 * that.
 *
 * Usage:
 *   php scripts/verify-evidence.php <export.zip | extracted-directory> [--json] [--require-sealed]
 *
 * Exit codes: 0 no check failed, 1 usage or unreadable input, 2 at least one check failed
 * (with --require-sealed, including a manifest seal that did not pass).
 *
 * Deliberately dependency-free and standalone (no Composer autoload, no application boot),
 * like scripts/check-audit.php: a reader of an export should not need the application to
 * check it. The zip extension reads an archive (a directory needs none) and the openssl
 * extension checks the manifest signature; without openssl that one check is
 * NOT-RECOMPUTABLE. The canonical encoding is PHP's json_encode with JSON_UNESCAPED_SLASHES and
 * JSON_UNESCAPED_UNICODE — the application's App\Domain\Signing\Fields\CanonicalValue — and
 * tests/Feature/Evidence/OfflineEvidenceVerifierTest.php holds the two to the same bytes.
 */

const EXIT_OK = 0;
const EXIT_USAGE = 1;
const EXIT_FAILED = 2;

const PASS = 'PASS';
const FAIL = 'FAIL';
const NOT_RECOMPUTABLE = 'NOT-RECOMPUTABLE';
const NOT_SEALED = 'NOT-SEALED';

const OPTION_JSON = '--json';
const OPTION_REQUIRE_SEALED = '--require-sealed';
const USAGE = "usage: php scripts/verify-evidence.php <export.zip | extracted-directory> [--json] [--require-sealed]\n";

const CANONICAL_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

const MANIFEST = 'manifest.json';
const MANIFEST_SIGNATURE = 'manifest.json.p7s';
const EVIDENCE = 'evidence.json';
const CERTIFICATE = 'seal-certificate.pem';

const ATTESTATION_V1 = 'esign.attestation.v1';
const ATTESTATION_V2 = 'esign.attestation.v2';
const DOCUMENT_SET_ENCODING = 'esign.document_set.v1';

exit(main($argv));

/**
 * @param  array<int, string>  $argv
 */
function main(array $argv): int
{
    // The application relies on PHP's shortest round-trip float spelling; say so rather than
    // inherit whatever an ini file chose.
    ini_set('serialize_precision', '-1');

    $arguments = array_slice($argv, 1);
    $json = in_array(OPTION_JSON, $arguments, true);
    $requireSealed = in_array(OPTION_REQUIRE_SEALED, $arguments, true);
    $paths = array_values(array_filter(
        $arguments,
        static fn (string $argument): bool => ! in_array($argument, [OPTION_JSON, OPTION_REQUIRE_SEALED], true),
    ));

    if (count($paths) !== 1) {
        fwrite(STDERR, USAGE);

        return EXIT_USAGE;
    }

    try {
        $bundle = openBundle($paths[0]);
        $results = verifyBundle($bundle);

        if ($requireSealed) {
            $requirement = requireSealed($results);
            $results[] = $requirement;
        }
    } catch (RuntimeException|JsonException $e) {
        fwrite(STDERR, 'verify-evidence: '.$e->getMessage()."\n");

        return EXIT_USAGE;
    } finally {
        if (isset($bundle['zip']) && $bundle['zip'] instanceof ZipArchive) {
            $bundle['zip']->close();
        }
    }

    $failed = count(array_filter($results, static fn (array $result): bool => $result['status'] === FAIL));

    if ($json) {
        echo json_encode([
            'verifier' => 'esign.evidence-verifier.v1',
            'results' => $results,
            'summary' => summary($results),
        ], CANONICAL_FLAGS | JSON_PRETTY_PRINT)."\n";
    } else {
        foreach ($results as $result) {
            echo str_pad($result['status'], 17).$result['check'].'  '.$result['detail']."\n";
        }

        $counts = summary($results);
        echo "\n".$counts[PASS].' passed, '.$counts[FAIL].' failed, '.$counts[NOT_RECOMPUTABLE]
            ." not recomputable offline.\n";

        if ($counts[NOT_SEALED] > 0) {
            echo "The manifest is NOT sealed: nothing in this export detects a consistent rewrite of it.\n";
        }

        if (isset($requirement) && $requirement['status'] === FAIL) {
            echo OPTION_REQUIRE_SEALED." was given and the manifest seal did not pass, so this export FAILS.\n";
        }

        echo "A clean run means the export is internally consistent and, with a sealed manifest, unaltered since\n"
            ."the service signed it. It is the service vouching for itself, not an independent witness, and it\n"
            ."does not validate the PDF seal. Validate executed-agreement.pdf with a PDF signature validator.\n";
    }

    return $failed === 0 ? EXIT_OK : EXIT_FAILED;
}

/**
 * The verdict --require-sealed adds: PASS only when the manifest-seal check passed. Anything else
 * the manifest seal reported (NOT-SEALED, NOT-RECOMPUTABLE, FAIL) fails it, so a stripped or
 * uncheckable signature cannot leave the run clean. manifest-seal keeps its own status, so the
 * report still says which of those it was.
 *
 * @param  list<array{status: string, check: string, detail: string}>  $results
 * @return array{status: string, check: string, detail: string}
 */
function requireSealed(array $results): array
{
    $check = 'require-sealed';
    $seal = null;

    foreach ($results as $result) {
        if ($result['check'] === 'manifest-seal') {
            $seal = $result;
        }
    }

    if ($seal === null) {
        return result(FAIL, $check, OPTION_REQUIRE_SEALED.' was given and no manifest seal could be checked');
    }

    if ($seal['status'] === PASS) {
        return result(PASS, $check, 'the manifest seal passed, as '.OPTION_REQUIRE_SEALED.' requires');
    }

    $why = match ($seal['status']) {
        NOT_SEALED => 'the manifest is not sealed, so a stripped signature cannot be told apart from an unsealed export',
        NOT_RECOMPUTABLE => 'the manifest signature could not be checked here',
        default => 'the manifest signature did not verify',
    };

    return result(
        FAIL,
        $check,
        OPTION_REQUIRE_SEALED.' was given and manifest-seal is '.$seal['status'].': '.$why.' (see manifest-seal for the reason)',
    );
}

/**
 * @param  list<array{status: string, check: string, detail: string}>  $results
 * @return array<string, int>
 */
function summary(array $results): array
{
    $counts = [PASS => 0, FAIL => 0, NOT_RECOMPUTABLE => 0, NOT_SEALED => 0];

    foreach ($results as $result) {
        $counts[$result['status']]++;
    }

    return $counts;
}

// ---------------------------------------------------------------------------------------------
// Reading the export
// ---------------------------------------------------------------------------------------------

/**
 * @return array{zip: ZipArchive|null, dir: string|null}
 */
function openBundle(string $path): array
{
    if (is_dir($path)) {
        return ['zip' => null, 'dir' => rtrim($path, '/\\')];
    }

    if (! is_file($path)) {
        throw new RuntimeException('no such file or directory: '.$path);
    }

    if (! class_exists(ZipArchive::class)) {
        throw new RuntimeException('reading a ZIP needs the PHP zip extension; extract it and pass the directory instead');
    }

    $zip = new ZipArchive;

    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('not a readable ZIP archive: '.$path);
    }

    return ['zip' => $zip, 'dir' => null];
}

/**
 * Every member name in the export.
 *
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 * @return list<string>
 */
function memberNames(array $bundle): array
{
    $names = [];

    if ($bundle['zip'] instanceof ZipArchive) {
        for ($index = 0; $index < $bundle['zip']->numFiles; $index++) {
            $name = (string) $bundle['zip']->getNameIndex($index);

            if (! str_ends_with($name, '/')) {
                $names[] = $name;
            }
        }

        return $names;
    }

    foreach ((array) scandir((string) $bundle['dir']) as $name) {
        $name = (string) $name;

        // An extracted copy may carry a desktop's own clutter; it was never part of the export.
        if ($name === '' || $name[0] === '.' || $name === '__MACOSX') {
            continue;
        }

        if (is_file($bundle['dir'].DIRECTORY_SEPARATOR.$name)) {
            $names[] = $name;
        }
    }

    return $names;
}

/** A member name the export could have written: flat, no traversal. */
function safeName(string $name): bool
{
    return $name !== '' && preg_match('#[/\\\\]|^\.\.?$#', $name) !== 1 && ! str_contains($name, "\0");
}

/**
 * SHA-256 and byte count of one member, streamed, or null when it is absent.
 *
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 * @return array{sha256: string, bytes: int}|null
 */
function hashMember(array $bundle, string $name): ?array
{
    if (! safeName($name)) {
        return null;
    }

    if ($bundle['zip'] instanceof ZipArchive) {
        if ($bundle['zip']->locateName($name) === false) {
            return null;
        }

        $stream = $bundle['zip']->getStream($name);
    } else {
        $path = $bundle['dir'].DIRECTORY_SEPARATOR.$name;
        $stream = is_file($path) ? fopen($path, 'rb') : false;
    }

    if (! is_resource($stream)) {
        return null;
    }

    $context = hash_init('sha256');
    $bytes = 0;

    while (! feof($stream)) {
        $chunk = fread($stream, 1 << 20);

        if ($chunk === false) {
            break;
        }

        $bytes += strlen($chunk);
        hash_update($context, $chunk);
    }

    fclose($stream);

    return ['sha256' => hash_final($context), 'bytes' => $bytes];
}

/**
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 */
function readMember(array $bundle, string $name): ?string
{
    if (! safeName($name)) {
        return null;
    }

    if ($bundle['zip'] instanceof ZipArchive) {
        $contents = $bundle['zip']->getFromName($name);

        return is_string($contents) ? $contents : null;
    }

    $path = $bundle['dir'].DIRECTORY_SEPARATOR.$name;
    $contents = is_file($path) ? file_get_contents($path) : false;

    return is_string($contents) ? $contents : null;
}

// ---------------------------------------------------------------------------------------------
// The checks
// ---------------------------------------------------------------------------------------------

/**
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 * @return list<array{status: string, check: string, detail: string, computed?: string|null}>
 */
function verifyBundle(array $bundle): array
{
    $results = [];

    $manifestJson = readMember($bundle, MANIFEST);

    if ($manifestJson === null) {
        throw new RuntimeException('the export has no '.MANIFEST.'; this is not an e-sign evidence export');
    }

    $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($manifest) || ! is_array($manifest['files'] ?? null)) {
        throw new RuntimeException(MANIFEST.' does not list any files');
    }

    // 1. Every listed member is present with the digest and size the manifest records.
    $files = [];
    // The signature cannot be listed in the manifest it signs; the manifest-seal check below
    // accounts for it instead.
    $listed = [MANIFEST => true, MANIFEST_SIGNATURE => true];

    foreach ($manifest['files'] as $entry) {
        $name = (string) ($entry['file'] ?? '');
        $listed[$name] = true;
        $check = 'file:'.$name;
        $actual = hashMember($bundle, $name);

        if ($actual === null) {
            $results[] = result(FAIL, $check, 'listed in the manifest but not in the export');

            continue;
        }

        $files[$name] = $actual['sha256'];
        $matches = hash_equals((string) ($entry['sha256'] ?? ''), $actual['sha256'])
            && (int) ($entry['bytes'] ?? -1) === $actual['bytes'];

        $results[] = $matches
            ? result(PASS, $check, 'SHA-256 and size match the manifest', $actual['sha256'])
            : result(FAIL, $check, 'manifest records '.($entry['sha256'] ?? '?').' ('.($entry['bytes'] ?? '?')
                .' bytes); the file is '.$actual['sha256'].' ('.$actual['bytes'].' bytes)', $actual['sha256']);
    }

    foreach (memberNames($bundle) as $name) {
        if (! isset($listed[$name])) {
            $results[] = result(FAIL, 'file:'.$name, 'present in the export but not listed in the manifest');
        }
    }

    // 1a. The manifest seal, over the manifest's bytes exactly as they are in the export.
    $results[] = verifyManifestSeal($bundle, $manifest, $manifestJson);

    $evidenceJson = isset($files[EVIDENCE]) ? readMember($bundle, EVIDENCE) : null;

    if ($evidenceJson === null) {
        $results[] = result(FAIL, 'evidence', EVIDENCE.' is missing, so nothing else can be checked');

        return $results;
    }

    $evidence = json_decode($evidenceJson, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($evidence)) {
        $results[] = result(FAIL, 'evidence', EVIDENCE.' is not a JSON object');

        return $results;
    }

    $envelopeId = (string) ($evidence['envelope']['id'] ?? '');
    $results[] = $envelopeId !== '' && $envelopeId === (string) ($manifest['envelope'] ?? '')
        ? result(PASS, 'evidence:envelope', 'evidence and manifest name the same envelope ('.$envelopeId.')')
        : result(FAIL, 'evidence:envelope', 'evidence names "'.$envelopeId.'", the manifest "'.($manifest['envelope'] ?? '').'"');

    if (! in_array($evidence['encoding'] ?? null, ['esign.evidence.v1', 'esign.evidence.v2'], true)) {
        $results[] = result(FAIL, 'evidence:encoding', 'unknown evidence encoding "'.($evidence['encoding'] ?? '').'"; this verifier knows esign.evidence.v1 and v2');

        return $results;
    }

    $results[] = result(PASS, 'evidence:encoding', (string) $evidence['encoding']);

    // 2. Published artifacts and the seal certificate.
    foreach (verifyArtifacts($bundle, $evidence, $manifest, $files) as $result) {
        $results[] = $result;
    }

    // 3. The document (or document set) every acceptance binds.
    [$documentDigest, $documentResults] = verifyDocument($evidence, $files);
    $results = [...$results, ...$documentResults];

    // 4. Field schema, material values, and per-field value digests.
    [$schemaDigest, $schemaResult] = verifyCanonical(
        'field_schema_sha256',
        $evidence['field_schema'] ?? null,
        'this evidence does not carry the canonical field schema (esign.evidence.v1, or a schema that no longer '
            .'reproduces its digest); it can only be checked against the envelope record',
    );
    $results[] = $schemaResult;

    [$materialDigest, $materialResult] = verifyCanonical(
        'material_values_sha256',
        $evidence['material_values'] ?? null,
        'this evidence does not carry the canonical material values (esign.evidence.v1); they can only be '
            .'checked against the stored field values',
    );
    $results[] = $materialResult;

    $results = [...$results, ...verifyFieldValues($evidence)];

    // 5. The attestation chain.
    // Each acceptance must bind the digests this export records at the top. Where one could be
    // recomputed above, that is what it is compared with; where it could not, it is still compared
    // with the recorded digest, because consistency between two exported hashes needs no preimage.
    $bindTargets = [
        'document_sha256' => [
            $documentDigest ?? recordedDigest($evidence['document_set'] ?? $evidence['document'] ?? null),
            $documentDigest !== null,
        ],
        'field_schema_sha256' => [$schemaDigest ?? recordedDigest($evidence['field_schema'] ?? null), $schemaDigest !== null],
        'material_values_sha256' => [$materialDigest ?? recordedDigest($evidence['material_values'] ?? null), $materialDigest !== null],
    ];
    $results = [...$results, ...verifyChain($evidence, $envelopeId, $bindTargets)];

    // 6. The flat index repeats the digests recorded elsewhere, and nothing else.
    $results[] = verifyDigestIndex($evidence);

    // 7. Whether the evidence is bound into the seal: not in this export format.
    $results[] = result(
        NOT_RECOMPUTABLE,
        'seal-binding',
        'the evidence document is not bound into the PDF seal; the completion page of the sealed '
            .'executed-agreement.pdf prints each attestation SHA-256 for a reader to compare by eye',
    );

    return $results;
}

/**
 * @return array{status: string, check: string, detail: string, computed?: string|null}
 */
function result(string $status, string $check, string $detail, ?string $computed = null): array
{
    return [
        'status' => $status,
        'check' => $check,
        'detail' => $detail,
        ...($computed === null ? [] : ['computed' => $computed]),
    ];
}

/** The canonical JSON the application hashes. */
function canonical(mixed $value): string
{
    return json_encode($value, CANONICAL_FLAGS);
}

/** The export member that holds a published artifact, or null for one this verifier does not know. */
function artifactMember(string $kind): ?string
{
    if ($kind === 'executed_pdf') {
        return 'executed-agreement.pdf';
    }

    if ($kind === 'completion_report') {
        return 'completion-report.pdf';
    }

    if (preg_match('/^executed_document:(\d+)$/', $kind, $match) === 1) {
        return 'executed-document-'.$match[1].'.pdf';
    }

    return null;
}

/**
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 * @param  array<string, mixed>  $evidence
 * @param  array<string, mixed>  $manifest
 * @param  array<string, string>  $files
 * @return list<array{status: string, check: string, detail: string, computed?: string|null}>
 */
function verifyArtifacts(array $bundle, array $evidence, array $manifest, array $files): array
{
    $results = [];

    foreach ((array) ($evidence['artifacts'] ?? []) as $artifact) {
        $kind = (string) ($artifact['kind'] ?? '');
        $member = artifactMember($kind);
        $check = 'artifact:'.$kind;

        if ($member === null || ! isset($files[$member])) {
            $results[] = result(NOT_RECOMPUTABLE, $check, 'the export does not contain this artifact');

            continue;
        }

        $results[] = hash_equals((string) ($artifact['sha256'] ?? ''), $files[$member])
            ? result(PASS, $check, $member.' is the published artifact the evidence names', $files[$member])
            : result(FAIL, $check, 'evidence records '.($artifact['sha256'] ?? '?').'; '.$member.' is '.$files[$member], $files[$member]);
    }

    $recorded = strtolower((string) ($evidence['seal']['certificate_sha256'] ?? ''));

    if ($recorded !== strtolower((string) ($manifest['seal_certificate_sha256'] ?? ''))) {
        $results[] = result(FAIL, 'seal-certificate', 'the evidence and the manifest record different seal certificates');
    } elseif (! isset($files[CERTIFICATE])) {
        $results[] = result(NOT_RECOMPUTABLE, 'seal-certificate', 'the export carries no seal certificate file');
    } else {
        $fingerprint = leafFingerprint((string) readMember($bundle, CERTIFICATE));

        $results[] = $fingerprint !== null && hash_equals($recorded, $fingerprint)
            ? result(PASS, 'seal-certificate', 'the bundled leaf certificate\'s DER SHA-256 is the one the evidence records', $fingerprint)
            : result(FAIL, 'seal-certificate', 'the bundled leaf certificate is '.($fingerprint ?? 'unreadable').', the evidence records '.$recorded, $fingerprint);
    }

    return $results;
}

/**
 * The manifest seal: a detached CMS signature over the exact bytes of manifest.json, by the
 * certificate the manifest itself names in `manifest_seal`.
 *
 * Only the signature is checked. Whether the signing certificate chains to anything a reader
 * trusts is not: the CMS carries the chain the service configured, and a relying party who
 * wants that judgement makes it against their own anchors, as for the PDF seal.
 *
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 * @param  array<string, mixed>  $manifest
 * @return array{status: string, check: string, detail: string, computed?: string|null}
 */
function verifyManifestSeal(array $bundle, array $manifest, string $manifestBytes): array
{
    $check = 'manifest-seal';
    $seal = is_array($manifest['manifest_seal'] ?? null) ? $manifest['manifest_seal'] : [];
    $claimsSealed = ($seal['sealed'] ?? null) === true;
    $signature = readMember($bundle, MANIFEST_SIGNATURE);

    if ($signature === null) {
        if ($claimsSealed) {
            return result(FAIL, $check, 'the manifest records that it is sealed, but the export has no '.MANIFEST_SIGNATURE);
        }

        $reason = is_string($seal['reason'] ?? null) && $seal['reason'] !== ''
            ? $seal['reason']
            : 'the manifest records no manifest seal (an export written before manifests were sealed).';

        return result(
            NOT_SEALED,
            $check,
            MANIFEST.' is not sealed: '.$reason.' Nothing in this export detects a consistent rewrite of the manifest '
                .'and the files it lists, and a removed signature reads the same way, so an export from a deployment '
                .'that seals should be sealed',
        );
    }

    if (! $claimsSealed) {
        return result(FAIL, $check, 'the export carries '.MANIFEST_SIGNATURE.' but the manifest does not record that it is sealed, or by which key');
    }

    if (! function_exists('openssl_cms_verify')) {
        return result(NOT_RECOMPUTABLE, $check, 'checking the manifest signature needs the PHP openssl extension');
    }

    $recorded = strtolower(is_string($seal['certificate_sha256'] ?? null) ? $seal['certificate_sha256'] : '');
    $keyId = is_scalar($seal['seal_key_id'] ?? null) ? (string) $seal['seal_key_id'] : '';
    $signer = cmsSignerFingerprint($manifestBytes, $signature);

    if ($signer === null) {
        return result(FAIL, $check, 'the detached signature in '.MANIFEST_SIGNATURE.' does not verify over the bytes of '.MANIFEST);
    }

    if ($recorded === '' || ! hash_equals($recorded, $signer)) {
        return result(
            FAIL,
            $check,
            'the signature verifies, but its signing certificate is '.$signer.' and the manifest records '
                .($recorded === '' ? 'none' : $recorded),
            $signer,
        );
    }

    return result(
        PASS,
        $check,
        'the detached CMS signature verifies over the exact bytes of '.MANIFEST.', made by seal key "'.$keyId
            .'" whose certificate SHA-256 is the one the manifest records (trust in that certificate is not checked)',
        $signer,
    );
}

/**
 * SHA-256 over the DER of the certificate that signed `$content`, or null when the detached DER
 * CMS signature does not verify over exactly those bytes.
 *
 * OpenSSL's CMS functions take file names, so the two inputs are written to private temporary
 * files for the length of the call. NOVERIFY skips the certificate path check, not the
 * signature check.
 */
function cmsSignerFingerprint(string $content, string $signature): ?string
{
    $directory = sys_get_temp_dir();
    $paths = [];

    foreach (['content' => $content, 'signature' => $signature, 'signers' => ''] as $role => $bytes) {
        $path = tempnam($directory, 'esign-verify-');

        if ($path === false || file_put_contents($path, $bytes) === false) {
            array_map('unlink', $paths);

            throw new RuntimeException('a temporary file for checking the manifest signature could not be written');
        }

        $paths[$role] = $path;
    }

    try {
        $verified = @openssl_cms_verify(
            $paths['content'],
            OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY,
            $paths['signers'],
            [],
            null,
            null,
            null,
            $paths['signature'],
            OPENSSL_ENCODING_DER,
        );

        $signers = $verified === true ? (string) file_get_contents($paths['signers']) : null;
    } finally {
        array_map('unlink', $paths);

        while (openssl_error_string() !== false) {
            // Drained so a failed check is not reported against a later call.
        }
    }

    return $signers === null ? null : leafFingerprint($signers);
}

/** SHA-256 of the DER of the first certificate in a PEM file. */
function leafFingerprint(string $pem): ?string
{
    if (preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $match) !== 1) {
        return null;
    }

    $der = base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);

    return $der === false ? null : hash('sha256', $der);
}

/**
 * @param  array<string, mixed>  $evidence
 * @param  array<string, string>  $files
 * @return array{0: string|null, 1: list<array{status: string, check: string, detail: string, computed?: string|null}>}
 */
function verifyDocument(array $evidence, array $files): array
{
    $set = $evidence['document_set'] ?? null;

    if (! is_array($set)) {
        $recorded = (string) ($evidence['document']['sha256'] ?? '');

        if (! isset($files['reviewed-revision.pdf'])) {
            return [null, [result(NOT_RECOMPUTABLE, 'document_sha256', 'the export does not contain reviewed-revision.pdf')]];
        }

        $computed = $files['reviewed-revision.pdf'];

        return [$computed, [hash_equals($recorded, $computed)
            ? result(PASS, 'document_sha256', 'reviewed-revision.pdf is the document every acceptance binds', $computed)
            : result(FAIL, 'document_sha256', 'evidence records '.$recorded.'; reviewed-revision.pdf is '.$computed, $computed)]];
    }

    $results = [];
    $members = [];
    $complete = true;

    foreach ((array) ($set['documents'] ?? []) as $member) {
        $position = (int) ($member['position'] ?? 0);
        $name = 'document-'.$position.'-reviewed-revision.pdf';
        $recorded = (string) ($member['sha256'] ?? '');
        $members[] = ['position' => $position, 'sha256' => $recorded];

        if (! isset($files[$name])) {
            $complete = false;
            $results[] = result(NOT_RECOMPUTABLE, 'document_sha256:'.$position, 'the export does not contain '.$name);

            continue;
        }

        $results[] = hash_equals($recorded, $files[$name])
            ? result(PASS, 'document_sha256:'.$position, $name.' is document '.$position.' of the set', $files[$name])
            : result(FAIL, 'document_sha256:'.$position, 'evidence records '.$recorded.'; '.$name.' is '.$files[$name], $files[$name]);
    }

    // The set digest is over the recorded member digests; each was compared with its file above.
    $computed = hash('sha256', json_encode(
        ['encoding' => DOCUMENT_SET_ENCODING, 'documents' => $members],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ));
    $recorded = (string) ($set['sha256'] ?? '');

    $results[] = hash_equals($recorded, $computed)
        ? result(PASS, 'document_sha256', 'the '.DOCUMENT_SET_ENCODING.' set digest recomputes'.($complete ? '' : ' (from the recorded member digests)'), $computed)
        : result(FAIL, 'document_sha256', 'evidence records '.$recorded.'; the set recomputes to '.$computed, $computed);

    return [$computed, $results];
}

/**
 * A digest whose input the evidence carries as a canonical JSON string.
 *
 * @return array{0: string|null, 1: array{status: string, check: string, detail: string, computed?: string|null}}
 */
function verifyCanonical(string $check, mixed $section, string $whyNot): array
{
    $recorded = is_array($section) ? (string) ($section['sha256'] ?? '') : '';
    $canonical = is_array($section) ? ($section['canonical_json'] ?? null) : null;

    if (! is_string($canonical)) {
        return [null, result(NOT_RECOMPUTABLE, $check, $whyNot)];
    }

    $computed = hash('sha256', $canonical);

    return [$computed, hash_equals($recorded, $computed)
        ? result(PASS, $check, 'recomputes from canonical_json', $computed)
        : result(FAIL, $check, 'evidence records '.$recorded.'; canonical_json hashes to '.$computed, $computed)];
}

/**
 * @param  array<string, mixed>  $evidence
 * @return list<array{status: string, check: string, detail: string, computed?: string|null}>
 */
function verifyFieldValues(array $evidence): array
{
    $material = [];
    $canonical = $evidence['material_values']['canonical_json'] ?? null;

    if (is_string($canonical)) {
        // Objects stay objects, so an empty `{}` re-encodes as `{}` rather than `[]`.
        $decoded = json_decode($canonical, false, 512, JSON_THROW_ON_ERROR);

        foreach (is_object($decoded) && is_array($decoded->values ?? null) ? $decoded->values : [] as $entry) {
            if (is_object($entry) && isset($entry->field)) {
                $material[(string) $entry->field] = $entry->value ?? null;
            }
        }
    }

    $results = [];

    foreach ((array) ($evidence['field_values'] ?? []) as $value) {
        $field = (string) ($value['field'] ?? '');
        $check = 'field_value_sha256:'.$field;
        $recorded = (string) ($value['value_sha256'] ?? '');

        if (! array_key_exists($field, $material)) {
            $results[] = result(
                NOT_RECOMPUTABLE,
                $check,
                'needs privileged input: value ('.($value['type'] ?? 'unknown').' field; a signer-specific value is '
                    .'drawn on the executed PDF but not exported as data)',
            );

            continue;
        }

        $computed = hash('sha256', canonical($material[$field]));
        $results[] = hash_equals($recorded, $computed)
            ? result(PASS, $check, 'recomputes from the material values', $computed)
            : result(FAIL, $check, 'evidence records '.$recorded.'; the material value hashes to '.$computed, $computed);
    }

    return $results;
}

/**
 * @param  array<string, mixed>  $evidence
 * @param  array<string, array{0: string|null, 1: bool}>  $top  each digest an acceptance binds: the one to compare with, and whether it was recomputed
 * @return list<array{status: string, check: string, detail: string, computed?: string|null}>
 */
function verifyChain(array $evidence, string $envelopeId, array $top): array
{
    $results = [];
    $previous = null;
    $unrecomputed = array_keys(array_filter($top, static fn (array $target): bool => $target[0] !== null && ! $target[1]));
    $missing = array_keys(array_filter($top, static fn (array $target): bool => $target[0] === null));

    foreach (array_values((array) ($evidence['attestation_chain'] ?? [])) as $index => $entry) {
        $id = (string) ($entry['attestation'] ?? '#'.$index);
        $digest = (string) ($entry['attestation_sha256'] ?? '');
        $prev = $entry['prev_attestation_sha256'] ?? null;

        // The link: works for every encoding, because prev is exported for every acceptance.
        $results[] = $prev === $previous
            ? result(PASS, 'attestation_link:'.$id, $previous === null ? 'first acceptance; no predecessor' : 'links to the previous acceptance')
            : result(FAIL, 'attestation_link:'.$id, 'prev_attestation_sha256 is '.json_encode($prev).'; the previous acceptance is '.json_encode($previous));

        // What it binds: the same document, schema and material values as the export.
        $mismatched = [];
        foreach ($top as $key => [$expected]) {
            if ($expected !== null && ! hash_equals($expected, (string) ($entry[$key] ?? ''))) {
                $mismatched[] = $key;
            }
        }

        $results[] = $mismatched === []
            ? result(PASS, 'attestation_binds:'.$id, 'binds the document, schema and material digests of this export'
                .($unrecomputed === [] ? '' : ' ('.implode(', ', $unrecomputed).' compared with the recorded digest, which could not be recomputed)')
                .($missing === [] ? '' : ' ('.implode(', ', $missing).' not recorded in this export)'))
            : result(FAIL, 'attestation_binds:'.$id, 'binds a different '.implode(', ', $mismatched).' from the one in this export');

        $encoding = (string) ($entry['encoding'] ?? ATTESTATION_V1);

        if ($encoding === ATTESTATION_V2) {
            $computed = hash('sha256', canonical(attestationV2Inputs($entry, $envelopeId)));
            $results[] = hash_equals($digest, $computed)
                ? result(PASS, 'attestation_sha256:'.$id, ATTESTATION_V2.' digest recomputes from the exported fields', $computed)
                : result(FAIL, 'attestation_sha256:'.$id, 'evidence records '.$digest.'; the exported fields hash to '.$computed, $computed);
        } elseif ($encoding === ATTESTATION_V1) {
            $privileged = $entry['privileged_inputs'] ?? ['session_ref', 'client_evidence'];
            $results[] = result(
                NOT_RECOMPUTABLE,
                'attestation_sha256:'.$id,
                ATTESTATION_V1.' needs privileged inputs: '.implode(', ', (array) $privileged)
                    .' (held only in the service\'s attestation record)',
            );
        } else {
            $results[] = result(FAIL, 'attestation_sha256:'.$id, 'unknown attestation encoding "'.$encoding.'"');
        }

        $previous = $digest;
    }

    return $results;
}

/** The `sha256` an evidence section records, when it records one. */
function recordedDigest(mixed $section): ?string
{
    $digest = is_array($section) ? ($section['sha256'] ?? null) : null;

    return is_string($digest) && $digest !== '' ? $digest : null;
}

/**
 * The esign.attestation.v2 input object, in its fixed key order.
 *
 * Mirrors App\Domain\Signing\Envelopes\AttestationDigest::computeV2(). Every value is a string
 * from the export, or null for the first acceptance's `prev`.
 *
 * @param  array<string, mixed>  $entry
 * @return array<string, string|null>
 */
function attestationV2Inputs(array $entry, string $envelopeId): array
{
    $string = static fn (string $key): string => is_scalar($entry[$key] ?? null) ? (string) $entry[$key] : '';
    $prev = $entry['prev_attestation_sha256'] ?? null;

    return [
        'encoding' => ATTESTATION_V2,
        'envelope' => $envelopeId,
        'recipient' => $string('recipient'),
        'document_sha256' => $string('document_sha256'),
        'field_schema_sha256' => $string('field_schema_sha256'),
        'material_values_sha256' => $string('material_values_sha256'),
        'consent_policy_version' => $string('consent_policy_version'),
        'session_ref_sha256' => $string('session_ref_sha256'),
        'accepted_at' => $string('accepted_at'),
        'verification_method' => $string('verification_method'),
        'client_evidence_sha256' => $string('client_evidence_sha256'),
        'prev' => $prev === null ? null : (string) $prev,
    ];
}

/**
 * Every digest_index entry matches the digest recorded in the body of the evidence.
 *
 * The index is a convenience copy, so a reader who trusts it instead of the body must not be
 * misled by an index that was edited on its own.
 *
 * @param  array<string, mixed>  $evidence
 * @return array{status: string, check: string, detail: string}
 */
function verifyDigestIndex(array $evidence): array
{
    $body = [
        'document_sha256' => $evidence['document_set']['sha256'] ?? $evidence['document']['sha256'] ?? null,
        'field_schema_sha256' => $evidence['field_schema']['sha256'] ?? null,
        'material_values_sha256' => $evidence['material_values']['sha256'] ?? null,
    ];

    foreach ((array) ($evidence['document_set']['documents'] ?? []) as $member) {
        $body['document_sha256:'.($member['position'] ?? '')] = $member['sha256'] ?? null;
    }

    foreach ((array) ($evidence['field_values'] ?? []) as $value) {
        $body['field_value_sha256:'.($value['field'] ?? '')] = $value['value_sha256'] ?? null;
    }

    foreach ((array) ($evidence['attestation_chain'] ?? []) as $entry) {
        $body['attestation_sha256:'.($entry['attestation'] ?? '')] = $entry['attestation_sha256'] ?? null;
    }

    foreach ((array) ($evidence['artifacts'] ?? []) as $artifact) {
        $body['artifact_sha256:'.($artifact['kind'] ?? '')] = $artifact['sha256'] ?? null;
    }

    $seen = [];
    $problems = [];

    foreach ((array) ($evidence['digest_index'] ?? []) as $entry) {
        $name = (string) ($entry['name'] ?? '');
        $seen[$name] = true;

        if (! array_key_exists($name, $body)) {
            $problems[] = $name.' names nothing in the evidence';
        } elseif ($body[$name] !== ($entry['value'] ?? null)) {
            $problems[] = $name.' differs from the body';
        }
    }

    foreach (array_keys($body) as $name) {
        if (! isset($seen[$name])) {
            $problems[] = $name.' is missing from the index';
        }
    }

    return $problems === []
        ? result(PASS, 'digest_index', 'every index entry repeats the digest recorded in the body')
        : result(FAIL, 'digest_index', implode('; ', $problems));
}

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
 *   - that the flat digest_index repeats exactly the digests recorded elsewhere;
 *   - the seal binding (esign.seal-binding.v1): each sealed PDF carries, inside its signature
 *     /ByteRange, a digest of the part of evidence.json that existed before it was sealed. The
 *     CMS is verified over that byte range with OpenSSL, its signer compared with the seal
 *     certificate the evidence records, and the digest recomputed from evidence.json.
 *
 * Each check prints PASS, FAIL, NOT-RECOMPUTABLE, NOT-SEALED or NOT-PRESENT with the reason.
 * NOT-RECOMPUTABLE is not a failure: it names evidence that needs records only the service
 * holds (an esign.attestation.v1 digest hashes the raw session reference and client evidence;
 * a signature image's digest needs the image) or a file this export does not contain.
 * NOT-SEALED is not a failure either, but it is not reassurance: it means nothing in the export
 * detects a consistent rewrite of the manifest and the files it lists. NOT-PRESENT is the seal
 * binding of an agreement finalized before evidence was bound into the seal: not a failure, and
 * the evidence then relies on the manifest seal alone. It is reported only when the PDF seal
 * still verifies over the whole file under the recorded certificate; otherwise FAIL, or
 * NOT-RECOMPUTABLE where the openssl extension is missing.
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
 * service seal key; with the seal binding passing, the bound evidence is also the evidence the
 * PDF was sealed over. It is not an independent witness — the service that wrote and signed it
 * could have written and signed a different, equally consistent record — and it does not
 * validate the PDF seal as a PAdES signature (trust, profile, timestamp); validate
 * executed-agreement.pdf with a PDF signature validator for that.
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
 * extension checks the manifest signature and the PDF seal under the seal binding; without
 * openssl those checks are NOT-RECOMPUTABLE. The canonical encoding is PHP's json_encode with JSON_UNESCAPED_SLASHES and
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
const NOT_PRESENT = 'NOT-PRESENT';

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
const SEAL_BINDING_V1 = 'esign.seal-binding.v1';
const SEAL_BINDING_NAMESPACE = 'https://github.com/bherila/e-sign/ns/seal-binding/1/';
const SEAL_BINDING_PREFIX = 'esignSeal';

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
            .' not recomputable offline'.($counts[NOT_PRESENT] > 0 ? ', '.$counts[NOT_PRESENT].' not present' : '').".\n";

        if ($counts[NOT_SEALED] > 0) {
            echo "The manifest is NOT sealed: nothing in this export detects a consistent rewrite of it.\n";
        }

        if ($counts[NOT_PRESENT] > 0) {
            echo "The evidence is not bound into the PDF seal (finalized before that was done): only the manifest\n"
                ."seal, if any, detects a consistent rewrite of evidence.json.\n";
        }

        if (isset($requirement) && $requirement['status'] === FAIL) {
            echo OPTION_REQUIRE_SEALED." was given and the manifest seal did not pass, so this export FAILS.\n";
        }

        echo "A clean run means the export is internally consistent and, with a sealed manifest, unaltered since\n"
            ."the service signed it. It is the service vouching for itself, not an independent witness, and it\n"
            ."does not validate the PDF seal as a PAdES signature. Validate executed-agreement.pdf with a PDF\n"
            ."signature validator.\n";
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
    $counts = [PASS => 0, FAIL => 0, NOT_RECOMPUTABLE => 0, NOT_SEALED => 0, NOT_PRESENT => 0];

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

    // 7. The evidence bound into each PDF seal.
    return [...$results, ...verifySealBindings($bundle, $evidence, $evidenceJson, $evidence['seal']['certificate_sha256'] ?? null)];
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

            throw new RuntimeException('a temporary file for checking a signature could not be written');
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

// ---------------------------------------------------------------------------------------------
// The seal binding
// ---------------------------------------------------------------------------------------------

/**
 * One check per sealed PDF the evidence names: the executed agreement (`seal-binding`) and, for a
 * document set, each document sealed on its own (`seal-binding:executed_document:<n>`).
 *
 * @param  array{zip: ZipArchive|null, dir: string|null}  $bundle
 * @param  array<string, mixed>  $evidence
 * @return list<array{status: string, check: string, detail: string, computed?: string|null}>
 */
function verifySealBindings(array $bundle, array $evidence, string $evidenceJson, mixed $certificateSha256): array
{
    $kinds = ['executed_pdf'];

    foreach ((array) ($evidence['artifacts'] ?? []) as $artifact) {
        $kind = (string) ($artifact['kind'] ?? '');

        if (str_starts_with($kind, 'executed_document:')) {
            $kinds[] = $kind;
        }
    }

    $recorded = is_array($evidence['seal_binding'] ?? null) ? $evidence['seal_binding'] : null;
    $results = [];

    foreach ($kinds as $kind) {
        $member = (string) artifactMember($kind);
        $pdf = readMember($bundle, $member);
        $check = $kind === 'executed_pdf' ? 'seal-binding' : 'seal-binding:'.$kind;

        $results[] = $pdf === null
            ? result(NOT_RECOMPUTABLE, $check, 'the export does not contain '.$member)
            : verifySealBinding($check, $member, $pdf, $evidenceJson, $recorded, is_string($certificateSha256) ? strtolower($certificateSha256) : '');
    }

    return $results;
}

/**
 * The binding one sealed PDF carries, checked against the evidence in the export.
 *
 * Passes only when all of these hold: exactly one binding in the file, wholly inside the
 * signature's /ByteRange; the /ByteRange covers the whole file but the signature itself; the CMS
 * verifies over that range (OpenSSL, no trust path); its signer is the seal certificate the
 * evidence records; evidence.json records the binding; and the digest recomputed from
 * evidence.json is the one sealed in.
 *
 * NOT-PRESENT (an agreement finalized before the binding) is reported only when evidence.json
 * records no binding, the file carries none, and the same signature checks pass: the PDF seal
 * verifies over the whole file under the recorded certificate. An export whose binding record
 * was stripped, or whose PDF was altered, cannot pass for one from before the binding.
 *
 * @param  array<string, mixed>|null  $recorded  evidence.json's `seal_binding`, if it has one
 * @return array{status: string, check: string, detail: string, computed?: string|null}
 */
function verifySealBinding(string $check, string $member, string $pdf, string $evidenceJson, ?array $recorded, string $certificateSha256): array
{
    $occurrences = substr_count($pdf, SEAL_BINDING_NAMESPACE);

    if ($occurrences > 1) {
        return result(FAIL, $check, $member.' carries more than one evidence binding');
    }

    if ($occurrences === 0 && $recorded !== null) {
        return result(FAIL, $check, 'evidence.json records a seal binding ('.($recorded['sha256'] ?? '?').'), but '
            .$member.' carries none');
    }

    if ($occurrences === 1 && $recorded === null) {
        return result(FAIL, $check, $member.' carries an evidence binding, but evidence.json records none: the record '
            .'was removed from the evidence, or the PDF is not this export\'s');
    }

    if ($occurrences === 0) {
        // Before the binding existed. Its absence is only meaningful if the seal still holds
        // over the whole file, so the same signature checks run first.
        $problem = sealSignatureProblem($check, $member, $pdf, signatureByteRange($pdf), $certificateSha256);

        return $problem ?? result(
            NOT_PRESENT,
            $check,
            $member.' carries no evidence binding, and its seal verifies over the whole file under the recorded '
                .'certificate: it was sealed before the evidence was bound into the seal. Not a failure; nothing but '
                .'the manifest seal detects a consistent rewrite of evidence.json, and the completion page sealed into '
                .'the PDF prints each attestation SHA-256 to compare by eye',
        );
    }

    $p = SEAL_BINDING_PREFIX;
    $pattern = '#<rdf:Description rdf:about="" xmlns:'.$p.'="'.preg_quote(SEAL_BINDING_NAMESPACE, '#').'">\s*'
        .'<'.$p.':Encoding>([^<]*)</'.$p.':Encoding>\s*'
        .'<'.$p.':DigestAlgorithm>([^<]*)</'.$p.':DigestAlgorithm>\s*'
        .'<'.$p.':EvidenceDigest>([^<]*)</'.$p.':EvidenceDigest>\s*'
        .'</rdf:Description>#';

    if (preg_match($pattern, $pdf, $match, PREG_OFFSET_CAPTURE) !== 1) {
        return result(FAIL, $check, $member.' names the seal-binding namespace but carries no readable binding');
    }

    [$encoding, $algorithm, $sealedDigest] = [$match[1][0], $match[2][0], $match[3][0]];
    $start = $match[0][1];
    $end = $start + strlen($match[0][0]);

    $range = signatureByteRange($pdf);
    $shape = signatureRangeProblem($member, $pdf, $range);

    if ($shape !== null) {
        return result(FAIL, $check, $shape);
    }

    [$a, $b, $c, $d] = $range;

    if (! (($start >= $a && $end <= $a + $b) || ($start >= $c && $end <= $c + $d))) {
        return result(FAIL, $check, 'the evidence binding in '.$member.' lies outside the signature /ByteRange');
    }

    $problem = sealSignatureProblem($check, $member, $pdf, $range, $certificateSha256);

    if ($problem !== null) {
        return $problem;
    }

    if ($encoding !== SEAL_BINDING_V1 || $algorithm !== 'sha256') {
        return result(NOT_RECOMPUTABLE, $check, $member.' is bound under '.$encoding.'/'.$algorithm.'; this verifier knows '
            .SEAL_BINDING_V1.'/sha256');
    }

    if (! hash_equals((string) ($recorded['sha256'] ?? ''), $sealedDigest)) {
        return result(FAIL, $check, 'evidence.json\'s seal_binding records '.($recorded['sha256'] ?? '?').'; '.$member
            .' is sealed over '.$sealedDigest);
    }

    $computed = hash('sha256', sealBindingPayload($evidenceJson));

    return hash_equals($sealedDigest, $computed)
        ? result(PASS, $check, $member.' commits, inside the signature /ByteRange that verifies under the recorded seal '
            .'certificate, to the evidence that existed before sealing ('.SEAL_BINDING_V1.'), and evidence.json reproduces it', $computed)
        : result(FAIL, $check, 'the bound part of evidence.json hashes to '.$computed.'; '.$member.' was sealed over '
            .$sealedDigest.': the evidence was altered after sealing, or is not this agreement\'s', $computed);
}

/**
 * Whether the PDF seal holds over the whole file under the recorded certificate: null when it
 * does, otherwise the result to report (FAIL, or NOT-RECOMPUTABLE without the openssl extension).
 *
 * Reading the /ByteRange numbers is the same PDF-syntax step the in-app validator
 * (App\Domain\Evidence\Sealing\TcLibPdfArtifactValidator) performs; this script loads no PDF
 * library, so it does it the same way. The numbers are only a candidate and are trusted for
 * nothing on their own. The range is accepted only when what OpenSSL proves holds as well:
 *
 *   1. it covers the whole file, from byte zero to the last byte, except one hole;
 *   2. the hole is exactly one PDF hex string, `<` and `>` included, and nothing else;
 *   3. that hex string is a CMS that OpenSSL verifies over precisely the bytes outside it;
 *   4. its signer is the seal certificate the evidence records.
 *
 * A decoy "/ByteRange [...]" (appended after the seal, or inside a stream) therefore cannot be
 * accepted: a range that leaves appended bytes uncovered fails 1, and any other range has no CMS
 * by the recorded key over exactly its bytes, so it fails 2, 3 or 4. This is not a validation of
 * the seal as a PAdES signature: the authority on that is the independent, library-backed
 * validators (pyHanko and DSS through scripts/validate-seal.sh and
 * scripts/validate-pades-profile.sh in CI).
 *
 * @param  array{int, int, int, int}|null  $range  the candidate from signatureByteRange()
 * @return array{status: string, check: string, detail: string, computed?: string|null}|null
 */
function sealSignatureProblem(string $check, string $member, string $pdf, ?array $range, string $certificateSha256): ?array
{
    $shape = signatureRangeProblem($member, $pdf, $range);

    if ($shape !== null) {
        return result(FAIL, $check, $shape);
    }

    [$a, $b, $c, $d] = $range;

    if (! function_exists('openssl_cms_verify')) {
        return result(NOT_RECOMPUTABLE, $check, 'checking the PDF signature over its byte range needs the PHP openssl extension');
    }

    // The hole between the brackets, handed to OpenSSL as it stands: OpenSSL decides where the
    // CMS ends inside the reserved space, and verifies it over exactly the bytes outside the hole.
    $cms = signatureContents(substr($pdf, $b + 1, $c - $b - 2));
    $signer = $cms === null ? null : cmsSignerFingerprint(substr($pdf, $a, $b).substr($pdf, $c, $d), $cms);

    if ($signer === null) {
        return result(FAIL, $check, 'the PDF signature of '.$member.' does not verify over its /ByteRange');
    }

    if ($certificateSha256 === '' || ! hash_equals($certificateSha256, $signer)) {
        return result(FAIL, $check, $member.' is sealed by certificate '.$signer.'; the evidence records '
            .($certificateSha256 === '' ? 'none' : $certificateSha256), $signer);
    }

    return null;
}

/**
 * Why a candidate /ByteRange cannot be the seal over the whole file, or null when its shape is
 * right: conditions 1 and 2 of sealSignatureProblem(). Arithmetic on the four numbers and two
 * byte comparisons; nothing here is trusted until OpenSSL has verified the CMS.
 *
 * @param  array{int, int, int, int}|null  $range
 */
function signatureRangeProblem(string $member, string $pdf, ?array $range): ?string
{
    if ($range === null) {
        return $member.' carries no signature /ByteRange';
    }

    [$a, $b, $c, $d] = $range;

    if ($a !== 0 || $b < 1 || $c < $b + 2 || $d < 0 || $c + $d !== strlen($pdf)) {
        return 'the signature /ByteRange of '.$member.' does not cover the whole file but the signature';
    }

    if ($pdf[$b] !== '<' || $pdf[$c - 1] !== '>') {
        return 'the hole the signature /ByteRange of '.$member.' leaves is not exactly one hex string';
    }

    return null;
}

/**
 * The canonical JSON an esign.seal-binding.v1 digest is over.
 *
 * Mirrors App\Domain\Evidence\Finalization\EvidenceSealBinding::payloadOf(): members copied
 * verbatim from evidence.json, decoded to objects so an empty `{}` stays `{}`, and null where
 * the document has no such member.
 */
function sealBindingPayload(string $evidenceJson): string
{
    $evidence = json_decode($evidenceJson, false, 512, JSON_THROW_ON_ERROR);

    if (! $evidence instanceof stdClass) {
        throw new JsonException('evidence.json is not a JSON object');
    }

    $set = $evidence->document_set ?? null;

    if ($set instanceof stdClass) {
        $set = clone $set;
        $set->documents = array_map(static function (mixed $member): mixed {
            if (! $member instanceof stdClass) {
                return $member;
            }

            $copy = clone $member;
            unset($copy->executed_document_sha256, $copy->executed_document_assurance_level_reached);

            return $copy;
        }, is_array($set->documents ?? null) ? $set->documents : []);
    }

    $report = null;

    foreach (is_array($evidence->artifacts ?? null) ? $evidence->artifacts : [] as $artifact) {
        if ($artifact instanceof stdClass && ($artifact->kind ?? null) === 'completion_report') {
            $report = $artifact;

            break;
        }
    }

    $timestamps = $evidence->timestamps ?? null;

    return canonical([
        'encoding' => SEAL_BINDING_V1,
        'evidence' => [
            'evidence_version' => $evidence->evidence_version ?? null,
            'encoding' => $evidence->encoding ?? null,
            'envelope' => $evidence->envelope ?? null,
            'document' => $evidence->document ?? null,
            'document_set' => $set,
            'field_schema' => $evidence->field_schema ?? null,
            'material_values' => $evidence->material_values ?? null,
            'field_values' => $evidence->field_values ?? null,
            'attestation_chain' => $evidence->attestation_chain ?? null,
            'completion_report' => $report,
            'acceptance_timestamps' => $timestamps instanceof stdClass ? ($timestamps->acceptance ?? null) : null,
            'limitations' => $evidence->limitations ?? null,
        ],
    ]);
}

/**
 * The four integers of the last /ByteRange in the file, or null: the candidate signed range.
 *
 * The same PDF-syntax read TcLibPdfArtifactValidator makes, and only a candidate: the caller
 * accepts it only once OpenSSL has verified a CMS by the recorded key over exactly the bytes it
 * covers, and it covers the whole file but the signature (see verifySealBinding()). One seal per
 * artifact is what the service writes, and the last dictionary is the one that must cover the
 * file.
 *
 * @return array{int, int, int, int}|null
 */
function signatureByteRange(string $pdf): ?array
{
    $found = preg_match_all('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $matches, PREG_SET_ORDER);

    if ($found === false || $found === 0) {
        return null;
    }

    $last = $matches[$found - 1];

    return [(int) $last[1], (int) $last[2], (int) $last[3], (int) $last[4]];
}

/**
 * The bytes of a signature's /Contents hex string, zero padding and all.
 *
 * Only the hex is decoded here. Where the CMS ends inside the reserved space is OpenSSL's to
 * decide: its DER reader takes one object and leaves the padding after it alone, so no ASN.1
 * framing is read in this script.
 */
function signatureContents(string $hex): ?string
{
    // Strictly hex: no whitespace or anything else is allowed in the hole, so no byte outside the
    // signed range can carry content.
    if ($hex === '' || strlen($hex) % 2 === 1 || ! ctype_xdigit($hex)) {
        return null;
    }

    $bytes = hex2bin($hex);

    return is_string($bytes) ? $bytes : null;
}

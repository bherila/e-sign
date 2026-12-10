<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use Carbon\CarbonImmutable;

/**
 * Reads back every retained object of the given classes and checks it is still the object its
 * reference recorded.
 *
 * For each non-exempt reference: the object must be present on its disk, readable to the end,
 * and, where the reference recorded a digest, hash to exactly that SHA-256. The digest is
 * recomputed by streaming the object through the storage adapter, never taken from an ETag
 * (docs/HANDOFF.md section 12).
 *
 * One object is often referenced many times — the review revision behind a template is also
 * behind every envelope sent from it. Each distinct object is read once per run and every
 * reference is then judged against that one reading, so a missing object fails every class
 * that retains it without being fetched again for each.
 *
 * Exempt references ({@see RetentionExemption}) are counted per reason and never read: bytes
 * removed on purpose are not a restore failure.
 */
final readonly class RetainedObjectVerifier
{
    /**
     * Distinct objects whose reading is remembered at once. Past this the memo is dropped and
     * an object referenced again is simply read again: the bound costs time, never correctness.
     */
    private const MEMO_LIMIT = 50_000;

    public function __construct(
        private RetainedObjectInventory $inventory,
        private ArtifactStore $store,
    ) {}

    /**
     * @param  list<RetainedObjectClass>|null  $classes  Null for every class this verifier reads
     *                                                   ({@see RetainedObjectClass::blobClasses()}).
     * @return list<RetainedObjectClassResult>
     */
    public function verify(?array $classes = null, ?CarbonImmutable $now = null): array
    {
        $classes ??= RetainedObjectClass::blobClasses();
        $now ??= CarbonImmutable::now();

        /** @var array<string, array{0: string, 1: string|null}> $readings Object key => [state, digest]. */
        $readings = [];
        $results = [];

        foreach ($classes as $class) {
            $result = new RetainedObjectClassResult($class);

            foreach ($this->inventory->references($class, $now) as $reference) {
                if ($reference->exemption !== null) {
                    $result->exempt($reference->exemption);

                    continue;
                }

                $key = $reference->disk."\0".$reference->path;
                if (! isset($readings[$key]) && count($readings) >= self::MEMO_LIMIT) {
                    $readings = [];
                }
                $readings[$key] ??= $this->read($reference->disk, $reference->path);
                [$state, $digest] = $readings[$key];

                match (true) {
                    $state === 'missing' => $result->fail($reference, RetainedObjectClassResult::MISSING, 'The object is not present on its disk.'),
                    $state === 'unreadable' => $result->fail($reference, RetainedObjectClassResult::UNREADABLE, 'The object could not be read back.'),
                    $reference->expectedSha256 !== null && ! hash_equals($reference->expectedSha256, (string) $digest) => $result->fail(
                        $reference,
                        RetainedObjectClassResult::DIGEST_MISMATCH,
                        sprintf('Recomputed SHA-256 %s does not match the recorded %s.', $digest, $reference->expectedSha256),
                    ),
                    default => $result->pass($reference),
                };
            }

            $results[] = $result;
        }

        return $results;
    }

    /**
     * @return array{0: 'present'|'missing'|'unreadable', 1: string|null}
     */
    private function read(string $disk, string $path): array
    {
        if ($disk === '' || $path === '') {
            return ['missing', null];
        }

        try {
            if (! $this->store->exists($disk, $path)) {
                return ['missing', null];
            }

            return ['present', $this->store->digestOf($disk, $path)];
        } catch (ArtifactStorageException) {
            return ['unreadable', null];
        }
    }
}

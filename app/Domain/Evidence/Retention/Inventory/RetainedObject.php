<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

/**
 * One reference to a stored object: which row names it, where it is, and what it must hash to.
 *
 * `reference` identifies the row (`table` and a public id, or the row id where the table has
 * none). It is what a report prints; the storage path is not, for the same reason
 * `ArtifactIntegrityVerifier` keeps keys out of its findings: a key carries the workspace and
 * the digest in a form somebody could paste into a request.
 */
final readonly class RetainedObject
{
    public function __construct(
        public RetainedObjectClass $class,
        public string $reference,
        public string $disk,
        public string $path,
        /** Lower-case hex SHA-256 the row recorded, or null where the row records none. */
        public ?string $expectedSha256,
        public ?RetentionExemption $exemption = null,
        /** The workspace's public id, where the row belongs to one. */
        public ?string $workspace = null,
    ) {}

    public function isExempt(): bool
    {
        return $this->exemption !== null;
    }
}

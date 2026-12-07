<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Inventory;

/**
 * What one class of retained objects looked like after a read-back: exact counts, and the first
 * few failures in detail.
 */
final class RetainedObjectClassResult
{
    public const MISSING = 'missing';

    public const UNREADABLE = 'unreadable';

    public const DIGEST_MISMATCH = 'digest_mismatch';

    /**
     * Failures kept in detail per class. The counts are always exact; a whole disk that did not
     * restore produces one failure per reference, and printing all of them helps nobody.
     */
    public const MAX_FINDINGS = 20;

    public int $checked = 0;

    public int $missing = 0;

    public int $unreadable = 0;

    public int $digestMismatches = 0;

    /** @var array<string, int> Exemption value => references skipped for it. */
    public array $exempt = [];

    /** @var list<array{reference: string, workspace: string|null, problem: string, detail: string}> */
    public array $findings = [];

    public function __construct(public readonly RetainedObjectClass $class) {}

    public function pass(RetainedObject $reference): void
    {
        $this->checked++;
    }

    public function fail(RetainedObject $reference, string $problem, string $detail): void
    {
        $this->checked++;

        match ($problem) {
            self::MISSING => $this->missing++,
            self::UNREADABLE => $this->unreadable++,
            default => $this->digestMismatches++,
        };

        if (count($this->findings) < self::MAX_FINDINGS) {
            $this->findings[] = [
                'reference' => $reference->reference,
                'workspace' => $reference->workspace,
                'problem' => $problem,
                'detail' => $detail,
            ];
        }
    }

    public function exempt(RetentionExemption $exemption): void
    {
        $this->exempt[$exemption->value] = ($this->exempt[$exemption->value] ?? 0) + 1;
    }

    public function problemCount(): int
    {
        return $this->missing + $this->unreadable + $this->digestMismatches;
    }

    public function passed(): bool
    {
        return $this->problemCount() === 0;
    }

    public function exemptCount(): int
    {
        return array_sum($this->exempt);
    }
}

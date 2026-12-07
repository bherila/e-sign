<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Evidence\Contracts\RetentionAnchors;
use Carbon\CarbonImmutable;
use Fiber;
use Illuminate\Database\Query\Builder;

/**
 * The real {@see RetentionAnchors}, paused once inside a Fiber right after it has answered.
 *
 * Every retention path asks this port whether a contract holds or keeps an envelope, and then
 * acts on the answer. Pausing *after* the answer is computed, and returning it unchanged on
 * resume, is the interleaving two workers produce: one has read, the other commits, and the
 * first goes on with what it read. The test does the other worker's commit while the Fiber is
 * suspended, so the race is deterministic and needs no sleeps.
 *
 * Outside a Fiber it never pauses, so the same binding serves the code that sets the scene.
 */
final class PausingRetentionAnchors implements RetentionAnchors
{
    private int $calls = 0;

    /**
     * @param  'holdReason'|'retentionReason'  $pauseAfter
     */
    public function __construct(
        private readonly RetentionAnchors $inner,
        private readonly string $pauseAfter,
    ) {}

    public function whereReleased(Builder $envelopes, CarbonImmutable $cutoff): Builder
    {
        return $this->inner->whereReleased($envelopes, $cutoff);
    }

    public function whereHeld(Builder $envelopes): Builder
    {
        return $this->inner->whereHeld($envelopes);
    }

    public function retentionReason(int $envelopeId, CarbonImmutable $cutoff): ?string
    {
        return $this->paused('retentionReason', $this->inner->retentionReason($envelopeId, $cutoff));
    }

    public function holdReason(int $envelopeId): ?string
    {
        return $this->paused('holdReason', $this->inner->holdReason($envelopeId));
    }

    public function lockFor(int $envelopeId): void
    {
        $this->inner->lockFor($envelopeId);
    }

    private function paused(string $method, ?string $answer): ?string
    {
        if ($method === $this->pauseAfter && Fiber::getCurrent() !== null && ++$this->calls === 1) {
            Fiber::suspend($method);
        }

        return $answer;
    }
}

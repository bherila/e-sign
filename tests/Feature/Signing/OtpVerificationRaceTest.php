<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Delivery\Mail\MailOutbox;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\GuestThrottle;
use App\Domain\Signing\Sessions\KeyedDigest;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\OtpChallenges;
use App\Domain\Signing\Sessions\OtpFlow;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningToken;
use Fiber;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GuestSigningScenario;
use Tests\Support\ReadsMailedOtpCodes;
use Tests\TestCase;

/**
 * Two verifications of one code at once, interleaved on purpose rather than by luck.
 *
 * No threads and no sleeps. Each verification runs in a `Fiber`, and `OtpChallenges::reached()`
 * — a no-op in the application — suspends it at the points between reading the challenge,
 * reserving an attempt, and consuming the code. The test then decides exactly what runs in
 * between, which is the situation two simultaneous requests produce and the only one the
 * conditional updates have to survive. One SQLite connection is shared, which is the point:
 * nothing here relies on a lock, only on each write's own predicate.
 */
class OtpVerificationRaceTest extends TestCase
{
    use ReadsMailedOtpCodes;
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function pausePoints(): array
    {
        return [
            'paused before reserving an attempt' => ['attempt.read'],
            'paused after reserving, before consuming' => ['attempt.reserved'],
        ];
    }

    #[DataProvider('pausePoints')]
    public function test_two_correct_submissions_consume_the_code_once(string $pauseAt): void
    {
        [$scenario, $otp, $flow] = $this->challenged();
        $code = $this->mailedOtpCode();
        $recipient = $scenario->recipient();

        $first = new Fiber(fn (): SigningOtpChallenge => $otp->verify($recipient, OtpPurpose::SessionStart, $code, $this->request(), $flow));
        $this->runUntil($first, $pauseAt);

        // The second submission runs start to finish while the first is paused.
        $winner = $otp->verify($recipient, OtpPurpose::SessionStart, $code, $this->request(), $flow);
        $this->assertNotNull($winner->verified_at);

        try {
            $first->resume();
            $this->fail('The second consumption of one code must be refused.');
        } catch (OtpRejected $rejected) {
            $this->assertSame('no_open_challenge', $rejected->reason);
        }

        $challenge = SigningOtpChallenge::query()->sole();
        $this->assertSame($winner->verified_at?->toIso8601String(), $challenge->verified_at?->toIso8601String());
        $this->assertNull($challenge->burned_at);
        $this->assertSame(1, AuditEvent::query()->where('action', 'signing.otp.verified')->count());
        $this->assertLessThanOrEqual(2, $challenge->attempts);
    }

    /**
     * Six wrong guesses arrive together against a budget of three. Every one of them has read
     * a count of zero before any of them writes, which is the worst case for a read-then-write
     * counter. Three comparisons happen, no more, and the right code is refused afterwards.
     */
    public function test_concurrent_wrong_guesses_cannot_spend_more_than_the_budget(): void
    {
        config()->set('esign.signing.otp.max_attempts', 3);

        [$scenario, $otp, $flow] = $this->challenged();
        $code = $this->mailedOtpCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        $recipient = $scenario->recipient();

        /** @var array<int, Fiber> $fibers */
        $fibers = [];

        for ($i = 0; $i < 6; $i++) {
            $fibers[$i] = new Fiber(fn (): SigningOtpChallenge => $otp->verify($recipient, OtpPurpose::SessionStart, $wrong, $this->request(), $flow));
            $this->assertSame('attempt.read', $fibers[$i]->start(), 'Every guess has read the count before any writes.');
        }

        $compared = 0;
        $reasons = [];

        // Round-robin: each guess advances one step at a time, in order, until all are done.
        while ($fibers !== []) {
            foreach ($fibers as $i => $fiber) {
                try {
                    $point = $fiber->resume();
                } catch (OtpRejected $rejected) {
                    $reasons[] = $rejected->reason;
                    unset($fibers[$i]);

                    continue;
                }

                if ($point === 'attempt.reserved') {
                    $compared++;
                }

                $this->assertFalse($fiber->isTerminated(), 'A wrong code never verifies.');
            }
        }

        $this->assertSame(3, $compared, 'Exactly the budget of comparisons happened.');
        $this->assertCount(6, $reasons);
        $this->assertSame(2, count(array_keys($reasons, 'wrong_code', true)));

        $challenge = SigningOtpChallenge::query()->sole();
        $this->assertSame(3, $challenge->attempts);
        $this->assertNotNull($challenge->burned_at);
        $this->assertNull($challenge->verified_at);
        $this->assertSame(1, AuditEvent::query()->where('action', 'signing.otp.exhausted')->count());

        // The budget is gone, so the right code is too.
        $this->expectException(OtpRejected::class);
        $otp->verify($recipient, OtpPurpose::SessionStart, $code, $this->request(), $flow);
    }

    /**
     * The last attempt is in flight with the right code when another guess arrives. The late
     * guess finds the budget spent and is refused without burning the challenge, because the
     * request holding the last attempt may be about to use it.
     */
    public function test_a_guess_after_the_budget_is_spent_does_not_burn_a_code_still_being_checked(): void
    {
        config()->set('esign.signing.otp.max_attempts', 2);

        [$scenario, $otp, $flow] = $this->challenged();
        $code = $this->mailedOtpCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        $recipient = $scenario->recipient();

        try {
            $otp->verify($recipient, OtpPurpose::SessionStart, $wrong, $this->request(), $flow);
        } catch (OtpRejected) {
            // First attempt spent.
        }

        $last = new Fiber(fn (): SigningOtpChallenge => $otp->verify($recipient, OtpPurpose::SessionStart, $code, $this->request(), $flow));
        $this->runUntil($last, 'attempt.reserved');

        try {
            $otp->verify($recipient, OtpPurpose::SessionStart, $wrong, $this->request(), $flow);
            $this->fail('A guess past the budget must be refused.');
        } catch (OtpRejected $rejected) {
            $this->assertSame('exhausted', $rejected->reason);
        }

        $last->resume();
        $this->assertTrue($last->isTerminated());
        $this->assertNotNull($last->getReturn()->verified_at);
        $this->assertSame(2, SigningOtpChallenge::query()->sole()->attempts);
    }

    /**
     * @return array{GuestSigningScenario, OtpChallenges, OtpFlow}
     */
    private function challenged(): array
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $otp = $this->interleavable();
        $flow = new OtpFlow(SigningToken::generate(), $issued->invitation->getKey());

        $otp->issue($scenario->recipient(), $scenario->envelope, OtpPurpose::SessionStart, $this->request(), $flow);

        return [$scenario, $otp, $flow];
    }

    /** `OtpChallenges` with its checkpoints wired to suspend the fiber it is running in. */
    private function interleavable(): OtpChallenges
    {
        return new class($this->app->make(Repository::class), $this->app->make(KeyedDigest::class), $this->app->make(MailOutbox::class), $this->app->make(AuditRecorder::class), $this->app->make(GuestThrottle::class)) extends OtpChallenges
        {
            protected function reached(string $checkpoint, SigningOtpChallenge $challenge): void
            {
                if (Fiber::getCurrent() !== null) {
                    Fiber::suspend($checkpoint);
                }
            }
        };
    }

    private function runUntil(Fiber $fiber, string $checkpoint): void
    {
        $point = $fiber->isStarted() ? $fiber->resume() : $fiber->start();

        while ($point !== $checkpoint) {
            $this->assertFalse($fiber->isTerminated(), 'The fiber finished before reaching '.$checkpoint.'.');
            $point = $fiber->resume();
        }
    }

    private function request(): Request
    {
        return Request::create('/sign', 'POST', server: ['REMOTE_ADDR' => '198.51.100.24']);
    }
}

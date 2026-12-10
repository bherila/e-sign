<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailOutbox;
use App\Domain\Delivery\Mail\MailRecipient;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Branding\BrandResolver;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Exceptions\GuestRateLimited;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use SensitiveParameter;

/**
 * Issues and checks the six-digit code some deployments require on top of the link.
 *
 * ## What a mailbox code is worth
 *
 * The invitation already went to this address, so a code sent to the same address
 * demonstrates *continued* access to the same mailbox. It is a second check on one factor,
 * not a second factor, and docs/HANDOFF.md section 9 is explicit that email OTP plus an
 * organizational seal is not an eIDAS advanced or qualified human signature. The evidence
 * model records it as `email_otp` and grades nothing.
 *
 * Where it does help is the case it was added for: a forwarded invitation. Somebody who was
 * sent the mail by the recipient can follow the link; they cannot receive the code, because
 * the code goes to the address on the envelope and never to the address that asked for it.
 *
 * ## Why the code is stored, and what that costs
 *
 * A code has to survive between two HTTP requests, so it is stored — as a *keyed* digest,
 * because six digits is a twenty-bit space and an unkeyed hash of a leaked table is
 * reversible in milliseconds ({@see KeyedDigest}).
 *
 * It is also, unavoidably, in `outbound_mails.context` until that row is pruned: the
 * transactional outbox renders from a persisted context, which is what makes delivery
 * recoverable after a crash (docs/delivery/mail.md). An operator with database access can
 * therefore read a live code. That does not make the check pointless — it is aimed at
 * somebody holding a forwarded link, not at the host administrator, and docs/HANDOFF.md
 * section 8 already requires saying plainly that a compromised host is outside what this
 * evidence model can defend against. docs/signing/guest-access.md says it there too.
 *
 * ## Limits
 *
 * Three ceilings, all through Laravel's `RateLimiter`, all keyed on digests rather than on
 * the address or the client IP itself:
 *
 * - issuance per destination address, so a mailbox cannot be used as a bullhorn;
 * - issuance per client address, so one prober cannot walk a list of recipients;
 * - verification per client address, on top of the per-challenge attempt count.
 *
 * The per-challenge count is the one that stops guessing: it lives on the row, so parallel
 * requests share it, and reaching it burns the challenge rather than merely pausing it.
 *
 * ## Whose code it is
 *
 * A challenge belongs to the attempt that asked for it ({@see OtpFlow}): the browser, through
 * the `esign_otp_flow` cookie, and for a session start the invitation link as well. Entering
 * the code, and relying on it afterwards, only works from that same attempt. Without the
 * binding a code verified in one browser counted for any other browser, and for any later
 * link, for the rest of its lifetime.
 *
 * ## Concurrency
 *
 * Every write that decides something is a conditional update rather than a read followed by a
 * save. An attempt is reserved with a compare-and-swap on the count it read, and only while the
 * count is under the ceiling, so parallel wrong guesses cannot spend more than the budget and
 * each one knows exactly which attempt it holds. A correct code is consumed with a
 * compare-and-swap on `verified_at IS NULL`, so two correct submissions at once consume it once.
 * {@see self::reached()} marks the points between those steps for tests that interleave two
 * verifications deliberately.
 */
class OtpChallenges
{
    public function __construct(
        private readonly Repository $config,
        private readonly KeyedDigest $digest,
        private readonly MailOutbox $outbox,
        private readonly AuditRecorder $audit,
        private readonly GuestThrottle $throttle,
    ) {}

    /**
     * Mail a fresh code, burning any that were outstanding for the same recipient and
     * purpose.
     *
     * Burning first is deliberate: two live codes for one prompt doubles the guessing
     * surface and makes "the code I was just sent" ambiguous to the person reading their
     * inbox.
     *
     * @throws GuestRateLimited
     */
    public function issue(
        EnvelopeRecipient $recipient,
        Envelope $envelope,
        OtpPurpose $purpose,
        Request $request,
        OtpFlow $flow,
    ): SigningOtpChallenge {
        return $this->issueBound(
            $recipient,
            $envelope,
            $purpose,
            ClientFingerprint::of($request, $this->digest)->ipHash,
            $flow->bindingHash($this->digest),
            $flow->invitationId,
        );
    }

    /**
     * {@see self::issue()}, for a caller that is not holding the request: a queued job that
     * decides whether to mail a code after the response has gone (`SpentLinkReverification`).
     *
     * It is given what `issue()` would have derived from the request and the flow — the
     * client's keyed address digest, the flow's binding digest, and the invitation the attempt
     * follows — and never the cookie value itself. Every limit and every write is the same.
     *
     * @throws GuestRateLimited
     */
    public function issueBound(
        EnvelopeRecipient $recipient,
        Envelope $envelope,
        OtpPurpose $purpose,
        string $ipHash,
        string $flowHash,
        ?int $invitationId,
    ): SigningOtpChallenge {
        $this->throttle->hit(
            'otp_issue_per_address',
            $this->digest->of('signing.otp.address', mb_strtolower($recipient->email)),
            (int) $this->config->get('esign.signing.otp.per_address_per_hour', 5),
        );

        $this->throttle->hit(
            'otp_issue_per_ip',
            $ipHash,
            (int) $this->config->get('esign.signing.otp.per_ip_per_hour', 20),
        );

        $now = CarbonImmutable::now();

        SigningOtpChallenge::query()
            ->where('recipient_id', $recipient->getKey())
            ->where('purpose', $purpose->value)
            ->whereNull('burned_at')
            ->whereNull('verified_at')
            ->update(['burned_at' => $now, 'updated_at' => $now]);

        $code = $this->generateCode();

        $challenge = SigningOtpChallenge::query()->create([
            'recipient_id' => $recipient->getKey(),
            'envelope_id' => $envelope->getKey(),
            'purpose' => $purpose->value,
            'code_hash' => $this->hash($code),
            'expires_at' => $now->addMinutes($this->ttlMinutes()),
            'ip_hash' => $ipHash,
            'flow_hash' => $flowHash,
            'invitation_id' => $invitationId,
        ]);

        $this->outbox->enqueue(
            MailKind::Otp,
            new MailRecipient($recipient->email, $recipient->name),
            new MailContext(
                recipientName: $recipient->name,
                senderName: $this->senderName($envelope),
                agreementTitle: $envelope->title,
                expiresAt: $challenge->expires_at,
                otpCode: $code,
            ),
            $envelope->workspace()->first(),
            $recipient,
        );

        // The code is not in this payload and must never be. An append-only audit table is
        // the last place a live credential should be written.
        $this->audit->record(
            AuditActor::system('signing.otp'),
            'signing.otp.issued',
            $challenge,
            [
                'recipient' => $recipient->public_id,
                'envelope' => $envelope->public_id,
                'purpose' => $purpose->value,
                'expires_at' => $challenge->expires_at->toIso8601String(),
            ],
        );

        return $challenge;
    }

    /**
     * Check a code against the outstanding challenge for this recipient, purpose and attempt.
     *
     * Returns the verified challenge. Every failure throws {@see OtpRejected}, and a wrong
     * code costs an attempt whether or not a challenge is outstanding — the per-IP limiter
     * is hit before anything is looked up, so an attacker cannot probe for free by aiming at
     * recipients with no challenge.
     *
     * A challenge another browser asked for is not outstanding for this one, so a code typed
     * into the wrong browser is refused without spending the right browser's attempts.
     *
     * @throws OtpRejected|GuestRateLimited
     */
    public function verify(
        EnvelopeRecipient $recipient,
        OtpPurpose $purpose,
        #[SensitiveParameter] string $code,
        Request $request,
        OtpFlow $flow,
    ): SigningOtpChallenge {
        $this->hitVerifyLimit($request);

        $now = CarbonImmutable::now();

        $challenge = $this->forFlow($recipient, $purpose, $flow)
            ->whereNull('burned_at')
            ->whereNull('verified_at')
            ->orderByDesc('id')
            ->first();

        if ($challenge === null) {
            throw OtpRejected::noOpenChallenge();
        }

        if ($challenge->expires_at->lessThanOrEqualTo($now)) {
            $this->burn($challenge, $now);

            throw OtpRejected::expired();
        }

        $maxAttempts = max(1, (int) $this->config->get('esign.signing.otp.max_attempts', 5));

        // Counted before the comparison, so a request that dies mid-flight still costs an
        // attempt, and reserved conditionally, so no comparison happens past the ceiling.
        $attempt = $this->reserveAttempt($challenge, $maxAttempts, $now);

        $this->reached('attempt.reserved', $challenge);

        if (! hash_equals($challenge->code_hash, $this->hash($code))) {
            $remaining = max(0, $maxAttempts - $attempt);

            if ($remaining === 0) {
                // Only the request holding the last attempt burns the challenge and records
                // that it did, so a burst of wrong guesses writes one `exhausted` row.
                if ($this->burn($challenge, $now)) {
                    $this->audit->record(
                        AuditActor::system('signing.otp'),
                        'signing.otp.exhausted',
                        $challenge,
                        ['recipient' => $recipient->public_id, 'purpose' => $purpose->value],
                    );
                }

                throw OtpRejected::exhausted();
            }

            throw OtpRejected::wrongCode($remaining);
        }

        // The code is consumed once. A second correct submission racing this one finds it
        // already verified and is refused, rather than writing a second verification.
        $consumed = SigningOtpChallenge::query()
            ->whereKey($challenge->getKey())
            ->whereNull('verified_at')
            ->whereNull('burned_at')
            ->update(['verified_at' => $now, 'updated_at' => $now]);

        if ($consumed !== 1) {
            throw OtpRejected::noOpenChallenge();
        }

        $challenge->refresh();

        $this->audit->record(
            AuditActor::system('signing.otp'),
            'signing.otp.verified',
            $challenge,
            [
                'recipient' => $recipient->public_id,
                'purpose' => $purpose->value,
                // Which code record, and over which channel: the evidence a reviewer reads to
                // see that the signer entered the code sent to them (issue #166).
                'channel' => 'email',
                'otp_challenge' => $challenge->public_id,
                'envelope' => $recipient->envelope?->public_id,
            ],
        );

        return $challenge;
    }

    /**
     * Refuse a code aimed at a recipient identifier nobody has, exactly as {@see verify()}
     * refuses one for a recipient with no outstanding challenge: the same per-client limiter
     * is spent first, and the same exception follows. The compatibility resolver uses it so an
     * unknown identifier is not a cheaper, unthrottled probe than a known one
     * (docs/security/review-2026-09.md finding G-3).
     *
     * @throws OtpRejected|GuestRateLimited
     */
    public function refuseWithoutRecipient(Request $request): never
    {
        $this->hitVerifyLimit($request);

        throw OtpRejected::noOpenChallenge();
    }

    /** @throws GuestRateLimited */
    private function hitVerifyLimit(Request $request): void
    {
        $this->throttle->hit(
            'otp_verify_per_ip',
            ClientFingerprint::of($request, $this->digest)->ipHash,
            (int) $this->config->get('esign.signing.otp.verify_per_ip_per_hour', 30),
        );
    }

    /**
     * Whether this attempt already answered a code for this purpose recently enough to count.
     *
     * Used by the session-start POST, which asks for the code and the Continue action in the
     * same submission; a resubmission after a validation failure elsewhere on the form must
     * not demand a second code. Only the same browser following the same link qualifies.
     */
    public function hasRecentVerification(EnvelopeRecipient $recipient, OtpPurpose $purpose, OtpFlow $flow): bool
    {
        return $this->recentVerification($recipient, $purpose, $flow) instanceof SigningOtpChallenge;
    }

    /**
     * The code this attempt most recently answered for this purpose, while it still counts.
     *
     * This is the record a session started on the strength of it cites (issue #166), so the
     * acceptance made in that session can name the code that admitted its author.
     */
    public function recentVerification(EnvelopeRecipient $recipient, OtpPurpose $purpose, OtpFlow $flow): ?SigningOtpChallenge
    {
        return $this->forFlow($recipient, $purpose, $flow)
            ->whereNotNull('verified_at')
            // A verified code is never burned by use. Burned here means withdrawn: the address
            // it was sent to was corrected (RecipientContactCorrector), so it no longer counts.
            ->whereNull('burned_at')
            ->where('verified_at', '>', CarbonImmutable::now()->subMinutes($this->ttlMinutes()))
            ->orderByDesc('verified_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * A point between two steps of {@see self::verify()} where a concurrent request could run.
     *
     * Does nothing. It exists so a test can stop one verification here, run another to
     * completion, and resume the first, which is the interleaving two simultaneous requests
     * produce and the only one the conditional updates have to survive.
     */
    protected function reached(string $checkpoint, SigningOtpChallenge $challenge): void {}

    /**
     * Challenges this attempt asked for.
     *
     * A challenge with no `flow_hash` belongs to no attempt and never matches: it was issued
     * before challenges were bound, and asking for another code is the answer.
     *
     * @return Builder<SigningOtpChallenge>
     */
    private function forFlow(EnvelopeRecipient $recipient, OtpPurpose $purpose, OtpFlow $flow): Builder
    {
        $query = SigningOtpChallenge::query()
            ->where('recipient_id', $recipient->getKey())
            ->where('purpose', $purpose->value)
            ->where('flow_hash', $flow->bindingHash($this->digest));

        return $flow->invitationId === null
            ? $query->whereNull('invitation_id')
            : $query->where('invitation_id', $flow->invitationId);
    }

    /**
     * Claim the next attempt on an open challenge, and say which one it is.
     *
     * A compare-and-swap on the count just read, bounded by the ceiling and by the challenge
     * still being open. Losing the swap means another request took an attempt in between, so
     * the count is read again; every loss is somebody else's win, so the loop ends within the
     * ceiling. Knowing the exact attempt is what lets only the holder of the last one burn the
     * challenge, and the bound is what keeps a burst of parallel guesses inside the budget.
     *
     * @throws OtpRejected
     */
    private function reserveAttempt(SigningOtpChallenge $challenge, int $maxAttempts, CarbonImmutable $now): int
    {
        while (true) {
            $current = SigningOtpChallenge::query()
                ->whereKey($challenge->getKey())
                ->whereNull('burned_at')
                ->whereNull('verified_at')
                ->value('attempts');

            if ($current === null) {
                throw OtpRejected::noOpenChallenge();
            }

            // Spent but not yet burned: the request holding the last attempt is still in
            // flight, and burning is its decision — it may be holding the right code.
            if ((int) $current >= $maxAttempts) {
                throw OtpRejected::exhausted();
            }

            $this->reached('attempt.read', $challenge);

            $reserved = SigningOtpChallenge::query()
                ->whereKey($challenge->getKey())
                ->where('attempts', (int) $current)
                ->whereNull('burned_at')
                ->whereNull('verified_at')
                ->update(['attempts' => (int) $current + 1, 'updated_at' => $now]);

            if ($reserved === 1) {
                $challenge->forceFill(['attempts' => (int) $current + 1]);

                return (int) $current + 1;
            }
        }
    }

    /** Burn an open challenge. True when this call is the one that burned it. */
    private function burn(SigningOtpChallenge $challenge, CarbonImmutable $now): bool
    {
        $burned = SigningOtpChallenge::query()
            ->whereKey($challenge->getKey())
            ->whereNull('burned_at')
            ->whereNull('verified_at')
            ->update(['burned_at' => $now, 'updated_at' => $now]);

        if ($burned === 1) {
            $challenge->forceFill(['burned_at' => $now]);
        }

        return $burned === 1;
    }

    /**
     * A uniformly distributed decimal code of the configured length.
     *
     * `random_int` rather than `rand`: this is a credential, and the modulo bias of the
     * obvious alternative is small but entirely avoidable.
     */
    private function generateCode(): string
    {
        $length = max(4, min(10, (int) $this->config->get('esign.signing.otp.length', 6)));

        return str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
    }

    private function hash(#[SensitiveParameter] string $code): string
    {
        return $this->digest->of('signing.otp.code', $code);
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) $this->config->get('esign.signing.otp.ttl_minutes', 10));
    }

    private function senderName(Envelope $envelope): string
    {
        // The workspace's brand name, falling back to its own name and then the product's.
        return app(BrandResolver::class)->forWorkspace($envelope->workspace()->first())->name;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\Models\SigningSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Creates, finds, extends, and ends guest signing sessions.
 *
 * The one rule this class exists to enforce is that **nothing here is reachable from a GET**.
 * `start()` consumes an invitation and writes a row, and the only caller is the POST behind
 * the landing page's Continue button. A mail-security scanner fetching every URL in a message
 * therefore changes nothing: it renders a page, and the credential it was holding is still
 * unspent when the recipient arrives (AGENTS.md, "GET is harmless"; docs/HANDOFF.md
 * section 8).
 *
 * `resolve()` is the other half. Every route past the landing page calls it, and it answers
 * with a session only when all of the following hold: the cookie is present, its verifier
 * matches a row, the row has not ended, the row has not expired, and the row's envelope is
 * the envelope in the URL. A public recipient ULID, an envelope ULID, and a guessed cookie
 * are all equally useless on their own.
 *
 * ## The sliding window
 *
 * A session expires on its own clock and each authorized request pushes that clock out
 * again. The alternative — a fixed window — means a person reading a forty-page agreement
 * carefully is logged out for reading it carefully, and it is exactly the class of person
 * this product should be least willing to interrupt. A request that arrives *after* the
 * window has passed is refused rather than renewed, so the sliding is an extension of a live
 * session and never a resurrection of a dead one.
 */
final class SigningSessionManager
{
    public function __construct(
        private readonly Repository $config,
        private readonly KeyedDigest $digest,
        private readonly SigningCookie $cookies,
        private readonly AuditRecorder $audit,
        private readonly EnvelopeEventSink $events,
    ) {}

    /**
     * Exchange a live invitation for a session. The only path that consumes a credential.
     *
     * The invitation and the session are written in one transaction, and the consume is a
     * compare-and-swap on `consumed_at IS NULL`: two simultaneous submissions of the same
     * form produce one session, and the loser is told the credential is spent rather than
     * being handed a second one.
     *
     * A `link+otp` session must name the code that admitted it, and a `link` session must not
     * name one: the session's `otp_challenge_ref` is what every acceptance made in it copies
     * into the evidence, so a mismatch here would put a verification method on an attestation
     * with nothing behind it. See {@see self::assertVerificationEvidence()}.
     *
     * @param  string|null  $returnUrl  Already validated by {@see ReturnUrlPolicy}; this
     *                                  method stores what it is given and validates nothing.
     *
     * @throws GuestAccessDenied
     * @throws LogicException when the verification and the code do not agree
     */
    public function start(
        RecipientInvitation $invitation,
        Request $request,
        SigningVerification $verification,
        InvitationIssuer $issuer,
        ?string $returnUrl = null,
        ?SigningOtpChallenge $otpChallenge = null,
    ): StartedSigningSession {
        $this->assertVerificationEvidence($invitation, $verification, $otpChallenge);

        $fingerprint = ClientFingerprint::of($request, $this->digest);
        $token = SigningToken::generate();
        $now = CarbonImmutable::now();

        $otpChallengeRef = $otpChallenge?->public_id;

        $session = DB::transaction(function () use ($invitation, $issuer, $fingerprint, $token, $now, $verification, $returnUrl, $otpChallengeRef): SigningSession {
            if (! $issuer->consume($invitation)) {
                throw GuestAccessDenied::invitationNotLive('consumed');
            }

            $created = SigningSession::query()->create([
                'recipient_id' => $invitation->recipient_id,
                'envelope_id' => $invitation->envelope_id,
                'invitation_id' => $invitation->getKey(),
                'session_token_hash' => SigningToken::hash($token),
                'ip_hash' => $fingerprint->ipHash,
                'user_agent_hash' => $fingerprint->userAgentHash,
                'verification_method' => $verification->value,
                'otp_challenge_ref' => $otpChallengeRef,
                'started_at' => $now,
                'expires_at' => $now->addMinutes($this->ttlMinutes()),
                'last_seen_at' => $now,
                'return_url' => $returnUrl,
            ]);

            $this->publishFirstView($invitation, $now);

            return $created;
        });

        $this->audit->record(
            AuditActor::system('signing.sessions'),
            'signing.session.started',
            $session,
            [
                'envelope_id' => $session->envelope_id,
                'recipient_id' => $session->recipient_id,
                'verification_method' => $verification->value,
                'otp_challenge' => $otpChallengeRef,
                // Whether a destination was accepted, not which one: the confirmation page
                // shows the URL, and an audit row does not need a second copy of it.
                'return_url_honoured' => $returnUrl !== null,
            ],
        );

        return new StartedSigningSession($session, $this->cookies->issue($token));
    }

    /**
     * Fail closed when the stated verification and the code offered for it disagree.
     *
     * Every caller is a controller that has just checked a code, so a disagreement is a
     * programming error rather than something a guest did, and it stops the session before
     * any row is written. A `link+otp` session needs a verified code of this recipient that has
     * not been withdrawn; a `link` session takes none.
     *
     * @throws LogicException
     */
    private function assertVerificationEvidence(
        RecipientInvitation $invitation,
        SigningVerification $verification,
        ?SigningOtpChallenge $otpChallenge,
    ): void {
        if ($verification !== SigningVerification::LinkOtp) {
            if ($otpChallenge !== null) {
                throw new LogicException('A session started without a code must not cite one.');
            }

            return;
        }

        if ($otpChallenge === null) {
            throw new LogicException('A link+otp session must cite the code that admitted it.');
        }

        if ((int) $otpChallenge->recipient_id !== (int) $invitation->recipient_id
            || $otpChallenge->verified_at === null
            || $otpChallenge->burned_at !== null
            || ($otpChallenge->public_id ?? '') === '') {
            throw new LogicException('A link+otp session must cite a verified code of the same recipient.');
        }
    }

    /**
     * `signing_request.viewed`, the first time this recipient opens the agreement and never
     * again (docs/delivery/envelope-events.md, "Viewed").
     *
     * Claimed with a compare-and-swap on `viewed_at IS NULL`, in the session's own transaction:
     * two first sessions at once (two tabs, a double submit) publish one event, and a session
     * that rolls back publishes none. Opening the link is not enough; a session has to start,
     * which is the first moment the person sees the agreement rather than a landing page.
     */
    private function publishFirstView(RecipientInvitation $invitation, CarbonImmutable $now): void
    {
        $claimed = EnvelopeRecipient::query()
            ->whereKey($invitation->recipient_id)
            ->whereNull('viewed_at')
            ->update(['viewed_at' => $now]);

        if ($claimed !== 1) {
            return;
        }

        $recipient = EnvelopeRecipient::query()->with('envelope.workspace')->find($invitation->recipient_id);

        if ($recipient === null || $recipient->envelope === null) {
            return;
        }

        $this->events->record($recipient->envelope, EnvelopeEvent::Viewed, [
            'recipient' => $recipient->public_id,
            'viewed_at' => $now->toIso8601String(),
        ]);
    }

    /**
     * The live session this request carries for this envelope, or throw.
     *
     * @throws GuestAccessDenied
     */
    public function require(Request $request, Envelope $envelope): SigningSession
    {
        $session = $this->liveSessionFromCookie($request);

        if ($session === null) {
            throw GuestAccessDenied::noSession();
        }

        // Scope, checked against the URL rather than assumed from the cookie. A guest who
        // holds a live session for envelope A and walks to envelope B's session routes gets
        // 403, not envelope A's document under envelope B's address.
        if ($session->envelope_id !== $envelope->getKey()) {
            throw GuestAccessDenied::sessionOutOfScope();
        }

        return $session;
    }

    /**
     * The live session this request carries that was started by spending this invitation,
     * or null.
     *
     * The question the original mail link asks when it is followed a second time from the
     * browser that already pressed Continue. Every one of these has to hold, and any other
     * cookie — none, an ended or expired session, one for another envelope, one for another
     * recipient, one started from a different invitation — answers null:
     *
     * - the cookie's verifier matches a session that has not ended or expired;
     * - that session covers the invitation's envelope and the invitation's recipient;
     * - `signing_sessions.invitation_id` is this invitation. A session started from a newer
     *   link, or through the compatibility resolver, is not reached through an older one.
     *
     * Read-only. It does not slide the expiry the way {@see self::touch()} does: a GET of the
     * mail link is not activity on the session page, and a scanner that somehow held the
     * cookie must not be able to keep a session alive by fetching it.
     */
    public function resumableFrom(Request $request, RecipientInvitation $invitation): ?SigningSession
    {
        $session = $this->liveSessionFromCookie($request);

        if ($session === null
            || $session->invitation_id === null
            || (int) $session->invitation_id !== (int) $invitation->getKey()
            || (int) $session->envelope_id !== (int) $invitation->envelope_id
            || (int) $session->recipient_id !== (int) $invitation->recipient_id) {
            return null;
        }

        return $session;
    }

    /** The session row the request's cookie names, when it has not ended or expired. */
    private function liveSessionFromCookie(Request $request): ?SigningSession
    {
        $token = $request->cookie(SigningCookie::NAME);

        if (! is_string($token) || ! SigningToken::looksWellFormed($token)) {
            return null;
        }

        $session = SigningSession::query()
            ->where('session_token_hash', SigningToken::hash($token))
            ->first();

        if ($session === null || ! $session->isLive()) {
            return null;
        }

        return $session;
    }

    /**
     * Push a live session's expiry out by a full window.
     *
     * Deliberately not called on the request that ends the session, and deliberately a plain
     * update rather than a `save()`: the row has no invariants to re-run and touching it
     * should not cost a model event.
     */
    public function touch(SigningSession $session): void
    {
        $now = CarbonImmutable::now();
        $expiresAt = $now->addMinutes($this->ttlMinutes());

        SigningSession::query()
            ->whereKey($session->getKey())
            ->whereNull('ended_at')
            ->update(['last_seen_at' => $now, 'expires_at' => $expiresAt, 'updated_at' => $now]);

        $session->forceFill(['last_seen_at' => $now, 'expires_at' => $expiresAt]);
    }

    /**
     * Close a session for a stated reason: the person signed, declined, or asked to stop.
     *
     * Returns the cookie that clears the browser's copy, so the caller cannot end the row
     * and leave the credential in place.
     */
    public function end(SigningSession $session, string $reason): void
    {
        $now = CarbonImmutable::now();

        SigningSession::query()
            ->whereKey($session->getKey())
            ->whereNull('ended_at')
            ->update(['ended_at' => $now, 'ended_reason' => mb_substr($reason, 0, 32), 'updated_at' => $now]);

        $session->forceFill(['ended_at' => $now, 'ended_reason' => $reason]);

        $this->audit->record(
            AuditActor::system('signing.sessions'),
            'signing.session.ended',
            $session,
            ['reason' => $reason],
        );
    }

    /**
     * The recipient a session speaks for, refreshed from the database.
     *
     * Always re-read. The recipient's state is the ordering guard (docs/signing/state-machine.md)
     * and a copy loaded when the session started would let somebody act after an earlier
     * stage reopened or after they had already signed in another tab.
     */
    public function recipientFor(SigningSession $session): EnvelopeRecipient
    {
        return EnvelopeRecipient::query()->whereKey($session->recipient_id)->firstOrFail();
    }

    /**
     * Refuse a recipient who is not currently allowed to act.
     *
     * The state machine enforces this too, and would refuse the write. Checking it here as
     * well is what lets the page say "you have already signed this" instead of rendering a
     * form whose submission is guaranteed to fail.
     *
     * @throws GuestAccessDenied
     */
    public function assertActive(EnvelopeRecipient $recipient): void
    {
        if ($recipient->state !== RecipientState::Active) {
            throw GuestAccessDenied::recipientNotActive($recipient->state->value);
        }
    }

    public function forgetCookie(): Cookie
    {
        return $this->cookies->forget();
    }

    private function ttlMinutes(): int
    {
        $minutes = (int) $this->config->get('esign.signing.session_ttl_minutes', 120);

        return max(1, $minutes);
    }
}

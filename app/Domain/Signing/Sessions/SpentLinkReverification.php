<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Exceptions\GuestRateLimited;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\Jobs\SendSpentLinkCode;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Carrying on from another browser with a link that has already been spent.
 *
 * Pressing Continue spends the invitation. The browser that pressed it can follow the mail link
 * back into its session (`SigningLandingController::resumeSpentLink()`); any other browser is
 * refused, because a spent link is not a credential any more. This is the way on from that
 * refusal without asking the sender: prove the mailbox again.
 *
 * ## Three steps, the first of which says nothing
 *
 * 1. **The press.** `request()` answers every refused invitation link the same way: it queues
 *    {@see SendSpentLinkCode} and the caller renders one neutral page ("if this link can still
 *    be used, we've sent a code…"). It does not look the token up. Unknown, spent, revoked,
 *    expired and garbage tokens cost the same queries, the same queue write and the same
 *    response, so neither the page, its headers nor the time it took says which one it was.
 * 2. **The decision.** {@see self::send()}, on the queue, mails a code only when the token is a
 *    spent invitation and nothing else (consumed; not revoked; not past its own expiry), its
 *    recipient is the active one and its envelope is still open for signing. The code goes to
 *    the address on the envelope, through the ordinary mailbox-code machinery
 *    ({@see OtpChallenges::issueBound()}): six digits, a keyed digest, ten minutes, five
 *    attempts on the row, bound to the asking browser's `esign_otp_flow` cookie *and* to this
 *    spent invitation.
 * 3. **The code.** {@see self::verify()} checks it in that same browser, for that same link, and
 *    hands over to {@see MailboxSessionOpener}, exactly as the compatibility resolver does: a
 *    fresh invitation minted and spent in the request, a `link+otp` session citing the code,
 *    and the spent link withdrawn with the reason {@see self::REVOKED_REASON}.
 *
 * ## Limits
 *
 * Four ceilings, all silent — over any of them the answer is still the neutral page and no
 * code goes out:
 *
 * - presses per client address per hour (`reverify_per_ip_per_hour`), counted before anything
 *   else and for every token alike;
 * - one code per recipient per `reverify_cooldown_seconds`, so two presses do not mail twice;
 * - codes per recipient per hour (`reverify_per_recipient_per_hour`);
 * - and the two issuance ceilings every mailbox code has (per destination address, per client).
 *
 * ## What it proves
 *
 * Continued access to the mailbox the invitation went to, and nothing more. It is the same
 * check the invitation link stood for, made again; not a second factor, and recorded as the
 * `email_otp` the resolver's flow records.
 */
final class SpentLinkReverification
{
    /** Why the spent link is withdrawn once its mailbox has been proved again through it. */
    public const REVOKED_REASON = 'spent_link_reverified';

    public function __construct(
        private readonly InvitationIssuer $invitations,
        private readonly OtpChallenges $otp,
        private readonly MailboxSessionOpener $opener,
        private readonly GuestThrottle $throttle,
        private readonly KeyedDigest $digest,
        private readonly AuditRecorder $audit,
        private readonly Repository $config,
    ) {}

    /**
     * The press of "Send me a code". The same work for every token.
     *
     * Over the per-client ceiling nothing is queued, which is a fact about the caller and not
     * about the token; the caller renders the same page either way.
     */
    public function request(
        Envelope $envelope,
        #[SensitiveParameter] string $token,
        Request $request,
        OtpFlow $flow,
    ): void {
        $ipHash = ClientFingerprint::of($request, $this->digest)->ipHash;

        try {
            $this->throttle->hit(
                'reverify_request_per_ip',
                $ipHash,
                (int) $this->config->get('esign.signing.otp.reverify_per_ip_per_hour', 20),
            );
        } catch (GuestRateLimited) {
            return;
        }

        $job = new SendSpentLinkCode(
            (int) $envelope->getKey(),
            SigningToken::hash($token),
            $flow->bindingHash($this->digest),
            $ipHash,
        );

        // On the queue the mail itself uses, so a worker that sends codes also decides them.
        // A deployment that runs jobs inline (`sync`) still answers before deciding: the job
        // runs once the response has been handed back, not while the caller waits for it.
        if ($this->config->get('queue.default') === 'sync') {
            dispatch($job)->afterResponse();

            return;
        }

        dispatch($job)->onQueue((string) $this->config->get('esign.mail.queue', 'mail'));
    }

    /**
     * Mail a code, when the token is a spent invitation that may still re-verify. Otherwise do
     * nothing, and say nothing: the caller has had its answer already.
     */
    public function send(int $envelopeId, string $tokenHash, string $flowHash, string $ipHash): void
    {
        $invitation = $this->invitations->findSpentByVerifier($envelopeId, $tokenHash);
        $recipient = $invitation?->recipient;

        if ($invitation === null || ! $recipient instanceof EnvelopeRecipient) {
            return;
        }

        try {
            DB::transaction(function () use ($invitation, $recipient, $flowHash, $ipHash): void {
                // Under the locks a contact correction and the state machine take (envelope,
                // then recipient), so the eligibility read here is the one the code is sent on.
                [$envelope, $locked] = $this->opener->lockForSigning($recipient);

                $current = RecipientInvitation::query()->whereKey($invitation->getKey())->first();

                if ($current === null
                    || ! InvitationIssuer::isOnlySpent($current)
                    || ! $this->opener->signable($envelope, $locked)) {
                    return;
                }

                $recipientKey = $this->digest->of('signing.reverify.recipient', (string) $locked->public_id);

                $this->throttle->hitWithin(
                    'reverify_cooldown',
                    $recipientKey,
                    1,
                    (int) $this->config->get('esign.signing.otp.reverify_cooldown_seconds', 60),
                );

                $this->throttle->hit(
                    'reverify_per_recipient',
                    $recipientKey,
                    (int) $this->config->get('esign.signing.otp.reverify_per_recipient_per_hour', 3),
                );

                $this->otp->issueBound(
                    $locked,
                    $envelope,
                    OtpPurpose::SpentLinkReverify,
                    $ipHash,
                    $flowHash,
                    (int) $current->getKey(),
                );
            });
        } catch (GuestRateLimited) {
            // Silent, like every other refusal on this path: the ceiling is enforced (nothing
            // was written and nothing mailed) and the caller was answered long ago.
        }
    }

    /**
     * The code, and — when it is the right one, from the browser that asked, for this link — a
     * session.
     *
     * A token that is not a spent invitation spends the same per-client verification budget a
     * real check does and is refused the same way, so the answer to a guessed code says nothing
     * about the token either.
     *
     * @throws OtpRejected|GuestRateLimited|GuestAccessDenied
     */
    public function verify(
        Envelope $envelope,
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $code,
        Request $request,
        OtpFlow $flow,
    ): StartedSigningSession {
        $invitation = $this->invitations->findSpent($envelope, $token);
        $recipient = $invitation?->recipient;

        if ($invitation === null || ! $recipient instanceof EnvelopeRecipient) {
            $this->throttle->hit(
                'otp_verify_per_ip',
                ClientFingerprint::of($request, $this->digest)->ipHash,
                (int) $this->config->get('esign.signing.otp.verify_per_ip_per_hour', 30),
            );

            throw OtpRejected::noOpenChallenge();
        }

        $challenge = $this->otp->verify(
            $recipient,
            OtpPurpose::SpentLinkReverify,
            $code,
            $request,
            $flow->forInvitation((int) $invitation->getKey()),
        );

        [, $started] = $this->opener->open($recipient, $challenge, $request, $invitation);

        // The trail says how this session came about in so many words: not a sender's resend,
        // not the compatibility resolver, but a spent link whose mailbox was proved again.
        $this->audit->record(
            AuditActor::system('signing.sessions'),
            'signing.spent_link.reverified',
            $started->session,
            [
                'envelope' => $envelope->public_id,
                'recipient' => $recipient->public_id,
                'spent_invitation' => $invitation->public_id,
                'invitation' => $started->session->invitation?->public_id,
                'otp_challenge' => $challenge->public_id,
                'channel' => 'email',
            ],
        );

        return $started;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Signing;

use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\ClientFingerprint;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Exceptions\GuestRateLimited;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\GuestThrottle;
use App\Domain\Signing\Sessions\InvitationIssuer;
use App\Domain\Signing\Sessions\KeyedDigest;
use App\Domain\Signing\Sessions\OtpChallenges;
use App\Domain\Signing\Sessions\OtpFlowCookie;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningSessionManager;
use App\Domain\Signing\Sessions\SigningVerification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Signing\ResolveLegacyRecipientRequest;
use App\Http\Requests\Signing\VerifyLegacyRecipientRequest;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /signing/{recipientPublicId}` — the compatibility URL, and the only way a bare
 * recipient identifier ever leads to signing.
 *
 * ## Why this exists at all
 *
 * The provider this application is compatible with addresses signing by recipient id alone:
 * possession of the identifier is the authorization. docs/HANDOFF.md section 8 refuses that
 * outright — "A public recipient UUID alone must not authorize signing … Do not sacrifice
 * authorization to preserve a URL construction shortcut" — but it also names the way out:
 * "A legacy `/signing/{recipientId}` resolver can require mailbox verification."
 *
 * That is exactly what this is. The identifier gets somebody to a form and nothing else. To
 * go further they have to state the address the invitation was sent to and then read a code
 * delivered to it, which is the same mailbox check the invitation link itself represents —
 * reconstructed, because the credential is missing.
 *
 * ## What it refuses to reveal
 *
 * Every response on the way in is identical whether or not the address is right. The page
 * never displays the address on file, never says "we sent a code to a…@example.com", and
 * never confirms a match; it says a code has been sent *if* the address matches, and means
 * the conditional. It does not show the agreement's title or the sender either, because
 * anyone holding the identifier would otherwise learn who is contracting with whom.
 *
 * A wrong code and a code that was never issued produce the same message for the same
 * reason. Both are rate limited per client address, and the code itself is limited per
 * destination address, so the resolver cannot be used to mail somebody repeatedly.
 *
 * ## What success produces
 *
 * A fresh invitation — minted, then immediately exchanged for a session in this same POST.
 * Two things follow from doing it here rather than bouncing through the landing page: the
 * mailbox check that just happened is not asked for a second time, and the credential is
 * never rendered into a page or a redirect, so it exists only inside this request. The
 * session records `link+otp`, because that is what was actually done, and cites the code that
 * was entered (`otp_challenge_ref`), so the acceptance made in it names that code in the
 * evidence exactly as one made after the landing page's code does.
 * `signing_sessions.invitation_id` keeps the credential chain readable afterwards.
 *
 * The code can only be entered in the browser that asked for it (the `esign_otp_flow` cookie,
 * {@see OtpFlowCookie}): somebody who learns a code by other means cannot spend it elsewhere.
 *
 * Minting an invitation also revokes any that were live, which is the honest consequence: a
 * recipient who resolves this way has proved mailbox access now, and the older link in that
 * mailbox stops working.
 */
class LegacyRecipientResolverController extends Controller
{
    use RendersGuestRefusals;

    public function __construct(
        private readonly OtpChallenges $otp,
        private readonly OtpFlowCookie $otpFlows,
        private readonly InvitationIssuer $invitations,
        private readonly SigningSessionManager $sessions,
        private readonly GuestThrottle $throttle,
        private readonly KeyedDigest $digest,
        private readonly Repository $config,
    ) {}

    /**
     * The form. A GET, and it reads two rows and renders — no code is sent, nothing is
     * consumed, nothing is recorded (AGENTS.md, "GET is harmless").
     */
    public function show(EnvelopeRecipient $recipient): Response
    {
        return response()->view('signing.legacy', [
            'emailUrl' => route('signing.legacy.request', ['recipient' => $recipient->public_id]),
            'verifyUrl' => route('signing.legacy.verify', ['recipient' => $recipient->public_id]),
            'awaitingCode' => false,
            'notice' => null,
            'error' => null,
            'otpLength' => $this->otpLength(),
        ]);
    }

    /**
     * Step one: the caller states an address, and a code goes out only if it is the right
     * one.
     *
     * ## Why the two limiters are handled differently
     *
     * `legacy_resolve_per_ip` is counted on every call, matching address or not, so its 429
     * says nothing about the address — it is a fact about the caller and is reported.
     *
     * The ceilings inside {@see OtpChallenges::issue()} are the opposite: they are only ever
     * reached on the branch that runs when the address *was* right. Letting one of them
     * surface as a 429 would turn this endpoint into the address oracle its whole design
     * exists to prevent — six posts of a guessed address, and a 429 on the sixth means the
     * guess was correct while a 200 means it was not. So a refusal from that branch is
     * swallowed and the neutral page is returned. The ceiling is still enforced: no
     * challenge is written and no mail is enqueued. Only the disclosure is withheld.
     */
    public function request(
        ResolveLegacyRecipientRequest $request,
        EnvelopeRecipient $recipient,
    ): Response {
        try {
            $this->throttle->hit(
                'legacy_resolve_per_ip',
                ClientFingerprint::of($request, $this->digest)->ipHash,
                (int) $this->config->get('esign.signing.otp.per_ip_per_hour', 20),
            );
        } catch (GuestRateLimited $limited) {
            return $this->tooManyAttempts($limited);
        }

        // The browser this code is asked from, and the only one it can be entered in. The
        // cookie is set whether or not the address matched, so the headers say no more than
        // the page does.
        $flow = $this->otpFlows->flowFor($request);

        if ($this->addressMatches($recipient, $request->email()) && $this->isSignable($recipient)) {
            try {
                // Matched again under the locks a contact correction takes (envelope, then
                // recipient). A correction that committed since the check above changed the
                // address, so nothing is sent; one that comes after burns this code.
                DB::transaction(function () use ($recipient, $request, $flow): void {
                    [$envelope, $locked] = $this->lockForSigning($recipient);

                    if ($this->addressMatches($locked, $request->email()) && $this->signable($envelope, $locked)) {
                        $this->otp->issue($locked, $envelope, OtpPurpose::LegacyResolve, $request, $flow);
                    }
                });
            } catch (GuestRateLimited) {
                // Deliberately silent. See the docblock.
            }
        }

        // The same page, the same wording, and the same status whether a code went out or
        // not. This is the whole reason the branch above is silent.
        return response()->view('signing.legacy', [
            'emailUrl' => route('signing.legacy.request', ['recipient' => $recipient->public_id]),
            'verifyUrl' => route('signing.legacy.verify', ['recipient' => $recipient->public_id]),
            'awaitingCode' => true,
            'notice' => 'If that address matches the one this agreement was sent to, a code is on its way to it.',
            'error' => null,
            'otpLength' => $this->otpLength(),
        ])->withCookie($this->otpFlows->issue($flow, OtpPurpose::LegacyResolve));
    }

    /** Step two: the code, and — if it is right — a session. */
    public function verify(
        VerifyLegacyRecipientRequest $request,
        EnvelopeRecipient $recipient,
    ): Response {
        $flow = $this->otpFlows->flowFor($request);

        try {
            $challenge = $this->otp->verify($recipient, OtpPurpose::LegacyResolve, $request->code(), $request, $flow);

            // Held in the order a contact correction takes them (envelope, then recipient), so
            // a correction either commits first, burns this code and is seen here, or waits
            // until the session below exists and then ends it with the rest.
            [$envelope, $started] = DB::transaction(function () use ($recipient, $challenge, $request): array {
                [$envelope, $locked] = $this->lockForSigning($recipient);

                // The code went to the address on file when it was sent. A correction since
                // then burned it, and the mailbox it proved is no longer this recipient's.
                if ($challenge->newQuery()->whereKey($challenge->getKey())->whereNull('burned_at')->doesntExist()) {
                    throw OtpRejected::noOpenChallenge();
                }

                if (! $this->signable($envelope, $locked)) {
                    throw GuestAccessDenied::recipientNotActive($locked->state->value);
                }

                // Minted and spent inside this request. The plaintext never reaches a page, a
                // redirect, or a log; it exists to create the row the session points back at.
                $issued = $this->invitations->issue($locked);

                return [$envelope, $this->sessions->start(
                    $issued->invitation->refresh(),
                    $request,
                    SigningVerification::LinkOtp,
                    $this->invitations,
                    otpChallenge: $challenge,
                )];
            });
        } catch (OtpRejected) {
            // One message for every rejection: a wrong code, an expired one, and one that was
            // never issued because the address did not match must be indistinguishable.
            return response()->view('signing.legacy', [
                'emailUrl' => route('signing.legacy.request', ['recipient' => $recipient->public_id]),
                'verifyUrl' => route('signing.legacy.verify', ['recipient' => $recipient->public_id]),
                'awaitingCode' => true,
                'notice' => null,
                'error' => 'That code is not correct, or it has expired. Ask for another one.',
                'otpLength' => $this->otpLength(),
            ], 422)->withCookie($this->otpFlows->issue($flow, OtpPurpose::LegacyResolve));
        } catch (GuestRateLimited $limited) {
            return $this->tooManyAttempts($limited);
        } catch (GuestAccessDenied $denied) {
            return $this->refuse($denied);
        }

        return redirect()
            ->route('signing.session.show', ['envelope' => $envelope->public_id], 303)
            ->withCookie($started->cookie);
    }

    /**
     * Constant-time comparison of the stated address against the one on file.
     *
     * `hash_equals` over the lower-cased strings rather than `===`. The timing difference on
     * a string comparison is small and this endpoint is rate limited, but the comparison is
     * the entire gate and there is no reason to leave the easy version in place.
     */
    private function addressMatches(EnvelopeRecipient $recipient, string $stated): bool
    {
        return hash_equals(mb_strtolower(trim($recipient->email)), $stated);
    }

    /** Whether anybody could sign as this recipient right now. */
    private function isSignable(EnvelopeRecipient $recipient): bool
    {
        $envelope = $recipient->envelope()->first();

        return $envelope instanceof Envelope && $this->signable($envelope, $recipient);
    }

    private function signable(Envelope $envelope, EnvelopeRecipient $recipient): bool
    {
        return in_array($envelope->state, [EnvelopeState::Sent, EnvelopeState::InProgress], true)
            && $recipient->state === RecipientState::Active;
    }

    /**
     * The envelope and the recipient, locked in the order a contact correction locks them,
     * so nothing here interleaves with one. Call inside a transaction.
     *
     * @return array{Envelope, EnvelopeRecipient}
     */
    private function lockForSigning(EnvelopeRecipient $recipient): array
    {
        $envelope = Envelope::query()->whereKey($recipient->envelope_id)->lockForUpdate()->firstOrFail();
        $locked = EnvelopeRecipient::query()->whereKey($recipient->getKey())->lockForUpdate()->firstOrFail();

        return [$envelope, $locked];
    }

    private function otpLength(): int
    {
        return (int) $this->config->get('esign.signing.otp.length', 6);
    }
}

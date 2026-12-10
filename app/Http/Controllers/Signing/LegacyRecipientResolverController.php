<?php

declare(strict_types=1);

namespace App\Http\Controllers\Signing;

use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\ClientFingerprint;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Exceptions\GuestRateLimited;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\GuestThrottle;
use App\Domain\Signing\Sessions\KeyedDigest;
use App\Domain\Signing\Sessions\MailboxSessionOpener;
use App\Domain\Signing\Sessions\OtpChallenges;
use App\Domain\Signing\Sessions\OtpFlowCookie;
use App\Domain\Signing\Sessions\OtpPurpose;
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
        private readonly MailboxSessionOpener $opener,
        private readonly GuestThrottle $throttle,
        private readonly KeyedDigest $digest,
        private readonly Repository $config,
    ) {}

    /**
     * The form. A GET, and it reads nothing and renders — no code is sent, nothing is
     * consumed, nothing is recorded (AGENTS.md, "GET is harmless").
     *
     * ## Why it does not look the recipient up
     *
     * Every well-formed identifier gets this same page, whether or not a recipient has it
     * (docs/security/review-2026-09.md finding G-3). The page shows nothing about the recipient
     * anyway, so the only thing a lookup could add is the difference between a 200 and a 404 —
     * which is an existence oracle and nothing else. Without the lookup the GET costs no query,
     * and the steps that do look the recipient up answer an unknown one exactly as they answer a
     * wrong address.
     *
     * It is still limited per client address (`legacy_show_per_ip`). The limiter's count lives
     * in the cache, not in the agreement, so a scanner fetching the link changes nothing a
     * signer can see.
     */
    public function show(Request $request, string $recipient): Response
    {
        try {
            $this->throttle->hit(
                'legacy_show_per_ip',
                ClientFingerprint::of($request, $this->digest)->ipHash,
                (int) $this->config->get('esign.signing.legacy_show_per_ip_per_hour', 60),
            );
        } catch (GuestRateLimited $limited) {
            return $this->tooManyAttempts($limited);
        }

        return response()->view('signing.legacy', $this->page($recipient, awaitingCode: false));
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
    public function request(ResolveLegacyRecipientRequest $request, string $recipient): Response
    {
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
        $found = $this->find($recipient);

        // An identifier nobody has is answered as a wrong address is: same page, same cookie.
        if ($found !== null && $this->addressMatches($found, $request->email()) && $this->isSignable($found)) {
            try {
                // Matched again under the locks a contact correction takes (envelope, then
                // recipient). A correction that committed since the check above changed the
                // address, so nothing is sent; one that comes after burns this code.
                DB::transaction(function () use ($found, $request, $flow): void {
                    [$envelope, $locked] = $this->opener->lockForSigning($found);

                    if ($this->addressMatches($locked, $request->email()) && $this->opener->signable($envelope, $locked)) {
                        $this->otp->issue($locked, $envelope, OtpPurpose::LegacyResolve, $request, $flow);
                    }
                });
            } catch (GuestRateLimited) {
                // Deliberately silent. See the docblock.
            }
        }

        // The same page, the same wording, and the same status whether a code went out or
        // not. This is the whole reason the branch above is silent.
        return response()->view('signing.legacy', $this->page(
            $recipient,
            awaitingCode: true,
            notice: 'If that address matches the one this agreement was sent to, a code is on its way to it.',
        ))->withCookie($this->otpFlows->issue($flow, OtpPurpose::LegacyResolve));
    }

    /** Step two: the code, and — if it is right — a session. */
    public function verify(VerifyLegacyRecipientRequest $request, string $recipient): Response
    {
        $flow = $this->otpFlows->flowFor($request);

        try {
            $found = $this->find($recipient);

            // An unknown identifier spends a verification attempt and is refused as a code
            // that was never issued is, because for it none ever was.
            if ($found === null) {
                $this->otp->refuseWithoutRecipient($request);
            }

            $challenge = $this->otp->verify($found, OtpPurpose::LegacyResolve, $request->code(), $request, $flow);

            // Minted, spent and opened in this request, under the locks a contact correction
            // takes. Shared with the spent-link flow: see MailboxSessionOpener.
            [$envelope, $started] = $this->opener->open($found, $challenge, $request);
        } catch (OtpRejected) {
            // One message for every rejection: a wrong code, an expired one, and one that was
            // never issued because the address did not match must be indistinguishable.
            return response()->view('signing.legacy', $this->page(
                $recipient,
                awaitingCode: true,
                error: 'That code is not correct, or it has expired. Ask for another one.',
            ), 422)->withCookie($this->otpFlows->issue($flow, OtpPurpose::LegacyResolve));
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
     * The recipient a well-formed identifier names, or null. The router has already refused
     * anything that is not a ULID, so this is one indexed query.
     */
    private function find(string $publicId): ?EnvelopeRecipient
    {
        return EnvelopeRecipient::query()->where('public_id', $publicId)->first();
    }

    /**
     * The page's data. Built from the identifier in the URL, never from a row, so a page for
     * a recipient that exists and one for an identifier nobody has are the same bytes.
     *
     * @return array<string, mixed>
     */
    private function page(string $recipient, bool $awaitingCode, ?string $notice = null, ?string $error = null): array
    {
        return [
            'emailUrl' => route('signing.legacy.request', ['recipient' => $recipient]),
            'verifyUrl' => route('signing.legacy.verify', ['recipient' => $recipient]),
            'awaitingCode' => $awaitingCode,
            'notice' => $notice,
            'error' => $error,
            'otpLength' => $this->otpLength(),
        ];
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

        return $envelope instanceof Envelope && $this->opener->signable($envelope, $recipient);
    }

    private function otpLength(): int
    {
        return (int) $this->config->get('esign.signing.otp.length', 6);
    }
}

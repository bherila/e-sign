<?php

declare(strict_types=1);

namespace App\Http\Controllers\Signing;

use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Exceptions\GuestRateLimited;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\OtpFlowCookie;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SpentLinkReverification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Signing\RequestSpentLinkCodeRequest;
use App\Http\Requests\Signing\VerifySpentLinkCodeRequest;
use Illuminate\Contracts\Config\Repository;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Send me a code" on a refused invitation link, and the code that follows it.
 *
 * The refusal page offers the button for every refused token alike, and `request()` answers
 * every press with the same page: the same bytes apart from the CSRF token, the same status,
 * the same headers and the same cookies, whatever the token was. Whether a code actually goes
 * out is decided after the response, on the queue ({@see SpentLinkReverification}).
 *
 * `verify()` takes the code. A wrong code, an expired one and one that was never sent — because
 * the token was not a spent link, or the browser is not the one that asked — produce the same
 * message. The right one, from the browser that asked, for this link, opens a session the way
 * the compatibility resolver does and withdraws the spent link.
 *
 * Neither page names the agreement, the sender, the recipient or the address: the caller has
 * shown no live credential for any of them (`RendersGuestRefusals`).
 */
class SpentLinkReverifyController extends Controller
{
    use RendersGuestRefusals;

    public function __construct(
        private readonly SpentLinkReverification $reverification,
        private readonly OtpFlowCookie $otpFlows,
        private readonly Repository $config,
    ) {}

    /** POST /sign/{envelope}/{token}/code. */
    public function request(RequestSpentLinkCodeRequest $request, Envelope $envelope, string $token): Response
    {
        // The browser a code would be bound to. Set in every case, as the compatibility
        // resolver sets it whether or not the address matched, so the headers say no more
        // than the page does.
        $flow = $this->otpFlows->flowFor($request);

        $this->reverification->request($envelope, $token, $request, $flow);

        return response()
            ->view('signing.reverify', $this->pageData($envelope, $token, notice: true))
            ->withCookie($this->otpFlows->issue($flow, OtpPurpose::SpentLinkReverify));
    }

    /** POST /sign/{envelope}/{token}/code/verify. */
    public function verify(VerifySpentLinkCodeRequest $request, Envelope $envelope, string $token): Response
    {
        $flow = $this->otpFlows->flowFor($request);

        try {
            $started = $this->reverification->verify($envelope, $token, $request->code(), $request, $flow);
        } catch (OtpRejected) {
            // One message for every rejection: wrong, expired, exhausted, and never sent.
            return response()
                ->view('signing.reverify', $this->pageData(
                    $envelope,
                    $token,
                    error: 'That code is not correct, or it has expired. Ask for another one.',
                ), 422)
                ->withCookie($this->otpFlows->issue($flow, OtpPurpose::SpentLinkReverify));
        } catch (GuestRateLimited $limited) {
            return $this->tooManyAttempts($limited);
        } catch (GuestAccessDenied $denied) {
            return $this->refuse($denied, reverifyUrl: $this->requestUrl($envelope, $token));
        }

        // Into the ordinary session page, as the Continue button and the resolver do.
        return redirect()
            ->route('signing.session.show', ['envelope' => $envelope->public_id], 303)
            ->withCookie($started->cookie);
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(Envelope $envelope, string $token, bool $notice = false, ?string $error = null): array
    {
        return [
            'requestUrl' => $this->requestUrl($envelope, $token),
            'verifyUrl' => route('signing.reverify.verify', ['envelope' => $envelope->public_id, 'token' => $token]),
            'notice' => $notice
                ? "If this link can still be used, we've sent a code to the address it was sent to."
                : null,
            'error' => $error,
            'otpLength' => (int) $this->config->get('esign.signing.otp.length', 6),
        ];
    }

    private function requestUrl(Envelope $envelope, string $token): string
    {
        return route('signing.reverify.request', ['envelope' => $envelope->public_id, 'token' => $token]);
    }
}

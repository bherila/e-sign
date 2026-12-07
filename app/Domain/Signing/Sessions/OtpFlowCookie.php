<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The cookie that ties a one-time code to the browser that asked for it.
 *
 * It carries a random value and nothing else. It is not a credential: holding it without the
 * code that was mailed achieves nothing, and the code without it is refused. It exists so the
 * check "the person who asked for this code is the person entering it" is made by the server
 * rather than assumed ({@see OtpFlow}).
 *
 * Same attributes as `esign_signing` ({@see SigningCookie}) except the path, which follows the
 * flow: `/sign` for the landing page's code and a spent link's, `/signing` for the compatibility
 * resolver's. A
 * browser that holds both sends each only to the surface it belongs to. A session cookie,
 * because the server-side challenge expires on its own clock and the cookie has no reason to
 * outlive the browser.
 *
 * The value is read back verbatim when it is well formed and replaced when it is not, so a
 * retry in the same browser keeps its flow and anything else starts a new one.
 */
final class OtpFlowCookie
{
    public const NAME = 'esign_otp_flow';

    public function __construct(private readonly SigningCookie $signing) {}

    /** The flow this request belongs to, starting a new one when the browser has none. */
    public function flowFor(Request $request, ?RecipientInvitation $invitation = null): OtpFlow
    {
        $held = $request->cookie(self::NAME);
        $invitationId = $invitation === null ? null : (int) $invitation->getKey();

        if (is_string($held) && SigningToken::looksWellFormed($held)) {
            return new OtpFlow($held, $invitationId);
        }

        return new OtpFlow(SigningToken::generate(), $invitationId);
    }

    public function issue(OtpFlow $flow, OtpPurpose $purpose): Cookie
    {
        return new Cookie(
            name: self::NAME,
            value: $flow->token(),
            expire: 0,
            path: self::pathFor($purpose),
            domain: null,
            secure: $this->signing->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    public static function pathFor(OtpPurpose $purpose): string
    {
        return match ($purpose) {
            OtpPurpose::SessionStart, OtpPurpose::SpentLinkReverify => SigningCookie::PATH,
            OtpPurpose::LegacyResolve => '/signing',
        };
    }
}

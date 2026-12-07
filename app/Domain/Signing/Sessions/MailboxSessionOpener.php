<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Exceptions\OtpRejected;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A mailbox code was just answered in place of an invitation credential: mint one, spend it,
 * and open the session, in one request.
 *
 * Two flows end here. The compatibility resolver at `/signing/{recipient}` has no credential
 * at all, and the spent-link flow ({@see SpentLinkReverification}) has one that is used up.
 * Both have just shown continued access to the address on the envelope, so both get what the
 * resolver has always given: a fresh invitation, minted and exchanged inside this request so
 * the plaintext never reaches a page, a redirect or a log, and a `link+otp` session that cites
 * the code that admitted it. The mailbox check that just happened is not asked for again, even
 * where the envelope requires a code, because this was that code.
 *
 * Minting revokes any live invitation of the recipient, which is the honest consequence: this
 * person proved mailbox access now, and an older link in that mailbox stops working. The
 * spent link a re-verification came through is withdrawn as well
 * ({@see InvitationIssuer::revokeSpent()}), so one spent link re-verifies once.
 */
final class MailboxSessionOpener
{
    public function __construct(
        private readonly InvitationIssuer $invitations,
        private readonly SigningSessionManager $sessions,
    ) {}

    /**
     * @param  RecipientInvitation|null  $spent  The used-up link a re-verification came
     *                                           through; null for the compatibility resolver.
     * @return array{Envelope, StartedSigningSession}
     *
     * @throws OtpRejected when the code was withdrawn since it was answered
     * @throws GuestAccessDenied when nobody may sign as this recipient now, or the spent link
     *                           was withdrawn since the code was sent
     */
    public function open(
        EnvelopeRecipient $recipient,
        SigningOtpChallenge $challenge,
        Request $request,
        ?RecipientInvitation $spent = null,
    ): array {
        // Held in the order a contact correction takes them (envelope, then recipient), so a
        // correction either commits first, burns this code and is seen here, or waits until
        // the session below exists and then ends it with the rest.
        return DB::transaction(function () use ($recipient, $challenge, $request, $spent): array {
            [$envelope, $locked] = $this->lockForSigning($recipient);

            // The code went to the address on file when it was sent. A correction since then
            // burned it, and the mailbox it proved is no longer this recipient's.
            if ($challenge->newQuery()->whereKey($challenge->getKey())->whereNull('burned_at')->doesntExist()) {
                throw OtpRejected::noOpenChallenge();
            }

            if (! $this->signable($envelope, $locked)) {
                throw GuestAccessDenied::recipientNotActive($locked->state->value);
            }

            $current = null;

            if ($spent !== null) {
                // Read again under the lock: a sender who withdrew the link, or a second
                // re-verification through it that won the race, has the last word.
                $current = RecipientInvitation::query()->whereKey($spent->getKey())->first();

                if ($current === null
                    || (int) $current->recipient_id !== (int) $locked->getKey()
                    || ! InvitationIssuer::isOnlySpent($current)) {
                    throw GuestAccessDenied::invitationNotLive($current?->refusalReason() ?? 'revoked');
                }
            }

            // Minted and spent inside this request. The plaintext never reaches a page, a
            // redirect, or a log; it exists to create the row the session points back at.
            $issued = $this->invitations->issue($locked);

            if ($current !== null) {
                $this->invitations->revokeSpent($current, SpentLinkReverification::REVOKED_REASON);
            }

            return [$envelope, $this->sessions->start(
                $issued->invitation->refresh(),
                $request,
                SigningVerification::LinkOtp,
                $this->invitations,
                otpChallenge: $challenge,
            )];
        });
    }

    /**
     * The envelope and the recipient, locked in the order a contact correction locks them,
     * so nothing here interleaves with one. Call inside a transaction.
     *
     * @return array{Envelope, EnvelopeRecipient}
     */
    public function lockForSigning(EnvelopeRecipient $recipient): array
    {
        $envelope = Envelope::query()->whereKey($recipient->envelope_id)->lockForUpdate()->firstOrFail();
        $locked = EnvelopeRecipient::query()->whereKey($recipient->getKey())->lockForUpdate()->firstOrFail();

        return [$envelope, $locked];
    }

    /** Whether anybody could sign as this recipient right now. */
    public function signable(Envelope $envelope, EnvelopeRecipient $recipient): bool
    {
        return in_array($envelope->state, [EnvelopeState::Sent, EnvelopeState::InProgress], true)
            && $recipient->state === RecipientState::Active;
    }
}

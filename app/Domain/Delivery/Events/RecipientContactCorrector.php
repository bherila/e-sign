<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Events;

use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Exceptions\ContactCorrectionRefused;
use App\Domain\Signing\Exceptions\IllegalTransition;
use App\Domain\Signing\Exceptions\StaleEnvelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\InvitationIssuer;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Domain\Signing\Sessions\SigningSessionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A sender's "Correct details": a recipient's name or address fixed after the agreement was
 * sent, before they acted (docs/delivery/mail.md, "Correcting a recipient after send").
 *
 * In one transaction:
 *
 * 1. The row is rewritten by the state machine's `correct_contact` transition, which decides
 *    whether the correction is allowed at all (EnvelopeStateMachine::correctRecipientContact()).
 * 2. When the address changed, everything the old address was given stops working: every live
 *    signing link is revoked (and every spent one, which could otherwise ask for a code to
 *    re-verify the mailbox), every open signing session is ended, and every code sent to it is
 *    burned, verified or not. Whoever holds the old mailbox can do nothing from here on, whether
 *    it is a stranger who received a mistyped invitation or a former address of the right person.
 * 3. The correction is audited by who asked and what changed — `name`, `email` or both — but not
 *    the values: an audit row is append-only, and the old address may be exactly the thing the
 *    person later asks to have erased.
 * 4. When the recipient is the one being waited on, a fresh invitation goes to the new address.
 *    A recipient whose stage has not been reached is sent nothing now; their invitation goes to
 *    the corrected address when it is.
 *
 * A name-only correction withdraws nothing and sends nothing: the same person, at the same
 * mailbox, with their name spelled right.
 */
final readonly class RecipientContactCorrector
{
    public function __construct(
        private EnvelopeStateMachine $machine,
        private InvitationIssuer $invitations,
        private SigningSessionManager $sessions,
        private InvitationResender $resender,
        private AuditRecorder $audit,
    ) {}

    /**
     * @return array{changed: list<string>, invitation: OutboundMail|null}
     *
     * @throws ContactCorrectionRefused|IllegalTransition|StaleEnvelope
     */
    public function correct(EnvelopeRecipient $recipient, string $name, string $email, AuditActor $actor): array
    {
        $name = trim($name);
        $email = trim($email);

        return DB::transaction(function () use ($recipient, $name, $email, $actor): array {
            $changes = $this->machine->correctRecipientContact($recipient, $name, $email);
            $changed = array_keys(array_filter($changes));

            if ($changed === []) {
                return ['changed' => [], 'invitation' => null];
            }

            /** @var EnvelopeRecipient $locked */
            $locked = EnvelopeRecipient::query()->with('envelope.workspace', 'envelope.creator')->lockForUpdate()->findOrFail($recipient->getKey());
            $invitation = null;

            if ($changes['email']) {
                $this->withdrawFromOldAddress($locked);
            }

            $this->audit->record($actor, 'signing.recipient.contact_corrected', $locked, [
                'envelope' => $locked->envelope->public_id,
                'recipient' => $locked->public_id,
                'changed' => $changed,
            ]);

            if ($changes['email']) {
                $invitation = $this->resender->reinviteAfterCorrection($locked, $actor);
            }

            return ['changed' => $changed, 'invitation' => $invitation];
        });
    }

    private function withdrawFromOldAddress(EnvelopeRecipient $recipient): void
    {
        $this->invitations->revokeAllFor($recipient, 'contact_corrected');
        // A spent link can still ask for a code to re-verify the mailbox it went to. That
        // mailbox is no longer this recipient's, so the link is withdrawn too.
        $this->invitations->revokeAllSpentFor($recipient, 'contact_corrected');

        SigningSession::query()
            ->where('recipient_id', $recipient->getKey())
            ->whereNull('ended_at')
            ->get()
            ->each(fn (SigningSession $session) => $this->sessions->end($session, 'contact_corrected'));

        $now = CarbonImmutable::now();

        SigningOtpChallenge::query()
            ->where('recipient_id', $recipient->getKey())
            ->whereNull('burned_at')
            ->update(['burned_at' => $now, 'updated_at' => $now]);
    }
}

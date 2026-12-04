<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Events;

use App\Domain\Delivery\Events\Exceptions\InvitationResendRefused;
use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailOutbox;
use App\Domain\Delivery\Mail\MailRecipient;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A sender's "Resend invitation": a fresh invitation to the recipient being waited on.
 *
 * What it does, in order:
 *
 * 1. Refuses unless the agreement is out for signature and this recipient is the one being
 *    waited on (`active`, already invited, not a copy recipient). See InvitationResendRefused.
 * 2. Refuses inside the cooldown after the last invitation or reminder to them
 *    (`esign.signing.resend_cooldown_minutes`).
 * 3. Mints a fresh signing link through the same port the first invitation used. Minting
 *    revokes the recipient's previous link (InvitationIssuer): whatever was sent before stops
 *    working, so a resend never widens the set of mailboxes that can sign.
 * 4. Writes a new `invitation` message — never a reset of the old row, which stays as the
 *    record of what happened to it — and an audit event naming who asked.
 *
 * Nothing in the signing state machine moves. A resend is a delivery action: the recipient
 * was already invited and stays exactly as far along as they were.
 *
 * The lock on the recipient row makes the cooldown hold under a double click or two tabs:
 * the second request waits, then sees the first one's message and is refused.
 */
final readonly class InvitationResender
{
    public function __construct(
        private SigningUrlMinter $signingUrls,
        private MailOutbox $outbox,
        private AuditRecorder $audit,
        private Repository $config,
    ) {}

    /**
     * @throws InvitationResendRefused
     */
    public function resend(EnvelopeRecipient $recipient, AuditActor $actor): OutboundMail
    {
        $this->assertResendable($recipient);

        return DB::transaction(function () use ($recipient, $actor): OutboundMail {
            /** @var EnvelopeRecipient $locked */
            $locked = EnvelopeRecipient::query()->with('envelope.workspace', 'envelope.creator')->lockForUpdate()->findOrFail($recipient->getKey());

            $this->assertResendable($locked);
            $this->assertCooledDown($locked);

            return $this->invite($locked, $actor, 'delivery.invitation.resent');
        });
    }

    /**
     * A fresh invitation to a recipient whose address was just corrected
     * (RecipientContactCorrector), inside the caller's transaction and under its lock.
     *
     * No cooldown: the last message went to an address that is no longer theirs, so it does not
     * count as having written to them. The state checks still apply; a correction to a recipient
     * who is not being waited on (a later stage, not yet invited) writes nothing, and their
     * invitation goes to the corrected address when their stage is reached.
     */
    public function reinviteAfterCorrection(EnvelopeRecipient $locked, AuditActor $actor): ?OutboundMail
    {
        if (! $this->isResendable($locked)) {
            return null;
        }

        return $this->invite($locked, $actor, 'delivery.invitation.resent_after_correction');
    }

    private function invite(EnvelopeRecipient $locked, AuditActor $actor, string $auditEvent): OutboundMail
    {
        $envelope = $locked->envelope;

        // Inside the transaction on purpose, unlike the first invitation: if the message
        // cannot be written, the link it would have carried must not be the one that
        // revoked the recipient's previous link.
        $signingUrl = $this->signingUrls->signingUrlFor($locked);

        $mail = $this->outbox->enqueue(
            kind: MailKind::Invitation,
            recipient: new MailRecipient((string) $locked->email, $locked->name),
            context: new MailContext(
                recipientName: $locked->name,
                senderName: EnvelopeAudience::senderName($envelope),
                agreementTitle: $envelope->title,
                actionUrl: $signingUrl,
                expiresAt: $envelope->expires_at,
                requestedAction: $locked->designation === RecipientDesignation::Approver
                    ? MailContext::ACTION_APPROVE
                    : null,
            ),
            workspace: $envelope->workspace,
            related: $locked,
        );

        $this->audit->record($actor, $auditEvent, $locked, [
            'envelope' => $envelope->public_id,
            'recipient' => $locked->public_id,
            'mail' => $mail->public_id,
        ]);

        return $mail;
    }

    /**
     * Whether resend() would get past its state checks now. The cooldown is not part of this:
     * the page offers the button and lets a press that is too soon say so.
     */
    public function isResendable(EnvelopeRecipient $recipient): bool
    {
        try {
            $this->assertResendable($recipient);

            return true;
        } catch (InvitationResendRefused) {
            return false;
        }
    }

    private function assertResendable(EnvelopeRecipient $recipient): void
    {
        $envelope = $recipient->envelope;

        // The deadline as well as the state: between `expires_at` and the expiry sweep the
        // envelope still reads `sent`, but the state machine already refuses an acceptance, so
        // an invitation then would be a link to something that cannot be signed.
        if ($envelope === null
            || ! in_array($envelope->state, [EnvelopeState::Sent, EnvelopeState::InProgress], true)
            || ($envelope->expires_at !== null && ! $envelope->expires_at->isFuture())) {
            throw InvitationResendRefused::notOpen();
        }

        if ($recipient->state !== RecipientState::Active
            || $recipient->designation === RecipientDesignation::Cc
            || $recipient->invited_at === null
            || ! is_string($recipient->email)
            || $recipient->email === '') {
            throw InvitationResendRefused::notWaiting();
        }
    }

    private function assertCooledDown(EnvelopeRecipient $recipient): void
    {
        $minutes = max(0, (int) $this->config->get('esign.signing.resend_cooldown_minutes', 10));

        if ($minutes === 0) {
            return;
        }

        $last = OutboundMail::query()
            ->whereIn('kind', array_map(static fn (MailKind $kind): string => $kind->value, RecipientDeliveryReader::SIGNING_KINDS))
            ->where('related_type', $recipient->getMorphClass())
            ->where('related_id', (string) $recipient->getKey())
            ->max('created_at');

        if ($last === null) {
            return;
        }

        $readyAt = Carbon::parse($last)->addMinutes($minutes);

        if ($readyAt->isFuture()) {
            throw InvitationResendRefused::tooSoon((int) max(1, Carbon::now()->diffInSeconds($readyAt)));
        }
    }
}

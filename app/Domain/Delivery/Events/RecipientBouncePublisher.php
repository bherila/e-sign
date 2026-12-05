<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Events;

use App\Domain\Delivery\Mail\Feedback\BounceReport;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Webhooks\OutboxWriter;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Publishes `signing_request.recipient.email_bounced` when a provider reports that a
 * signing invitation or reminder did not arrive.
 *
 * Called by MailFeedbackRecorder inside the transaction that records the report, so the
 * event commits with the feedback row it describes (the transactional-outbox rule,
 * docs/delivery/webhooks.md). This is the one event that is not a signing transition: a
 * bounce changes nothing in the state machine (docs/delivery/mail.md, "Signing never depends
 * on any of this"). It is information for the sender, who can correct the address and send
 * again before the request stalls.
 *
 * Published only when all of these hold, and otherwise the report is recorded on the mail and
 * nothing else happens:
 *
 * - the message is an **invitation or a reminder**, the two kinds that ask a recipient to act.
 *   A bounced completion notice or cancellation is worth an operator's attention but asks
 *   nothing of the sender's counterparty;
 * - it was written to an **envelope recipient** that still exists;
 * - it was sent to the address the recipient **still has**. A bounce for an address the sender
 *   has since corrected describes a problem already fixed, and announcing it would tell a
 *   receiver the current address is bad. The recipient's own email being gone (erased under
 *   retention) is the same case.
 */
final readonly class RecipientBouncePublisher
{
    public const EVENT = 'signing_request.recipient.email_bounced';

    public function __construct(private OutboxWriter $outbox) {}

    public function publish(OutboundMail $mail, BounceReport $bounce, ?CarbonInterface $occurredAt = null): bool
    {
        $recipient = $this->recipientFor($mail);

        if ($recipient === null) {
            return false;
        }

        $envelope = $recipient->envelope;
        $workspace = $envelope?->workspace;

        if ($envelope === null || $workspace === null) {
            return false;
        }

        $this->outbox->record(
            $workspace,
            self::EVENT,
            self::payload($envelope, $recipient, $bounce),
            $occurredAt === null ? null : CarbonImmutable::instance($occurredAt),
        );

        return true;
    }

    /**
     * The upstream shape: the request, the one recipient the bounce is about, the bounce, the
     * workspace. `recipients[]` carries the same single recipient, as every recipient-scoped
     * event here does (docs/delivery/envelope-events.md), and `recipient` is upstream's name for
     * it on this event; both are the one projection SigningRequestPayload builds.
     *
     * `will_retry` is always false. Neither provider retries a message it has reported as
     * bounced, and this application never resends one on its own: a reminder, if one is due,
     * is a new message with its own outcome.
     *
     * @return array<string, mixed>
     */
    public static function payload(
        Envelope $envelope,
        EnvelopeRecipient $recipient,
        BounceReport $bounce,
    ): array {
        $data = SigningRequestPayload::forRecipient($envelope, $recipient);

        return [
            'signing_request' => $data['signing_request'],
            'recipient' => $data['recipients'][0],
            'recipients' => $data['recipients'],
            'bounce' => $bounce->toArray() + ['will_retry' => false],
            'workspace' => $data['workspace'],
        ];
    }

    private function recipientFor(OutboundMail $mail): ?EnvelopeRecipient
    {
        if (! in_array($mail->kind, [MailKind::Invitation, MailKind::Reminder], true)) {
            return null;
        }

        if ($mail->related_type !== (new EnvelopeRecipient)->getMorphClass() || $mail->related_id === null) {
            return null;
        }

        $recipient = EnvelopeRecipient::query()->with('envelope.workspace')->find($mail->related_id);

        if ($recipient === null || ! is_string($recipient->email) || $recipient->email === '') {
            return null;
        }

        // An erased recipient's address and the mail's `to_email` are the same tombstone
        // (RecipientEraser), so they compare equal below; but the report is about the address
        // that was erased, and the tombstone is not something that bounced.
        if (($recipient->identity_snapshot['erased'] ?? false) === true) {
            return null;
        }

        if (mb_strtolower(trim($recipient->email)) !== mb_strtolower(trim((string) $mail->to_email))) {
            return null;
        }

        return $recipient;
    }
}

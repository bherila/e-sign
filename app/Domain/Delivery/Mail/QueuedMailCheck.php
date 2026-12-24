<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail;

use App\Domain\Delivery\Events\EnvelopeAudience;
use App\Domain\Delivery\Events\InvitationResender;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;

/**
 * Whether a message that has been waiting may still go to the address on its row.
 *
 * A row names its address when it is queued, and may be sent much later: after a worker was
 * down, or at the end of the retry schedule. By then a sender may have corrected the address
 * because it was somebody else's, or cancelled the agreement, and a member may have left the
 * workspace. Their links and codes are withdrawn at once; this keeps the message itself, which
 * names the agreement and the people on it, from following.
 *
 * Asked right before each attempt. A row that names nothing it is about is sent as it always was.
 */
final readonly class QueuedMailCheck
{
    /** The recipient has another address now, or is gone. */
    public const ADDRESS_CHANGED = 'address_changed';

    /** The agreement closed, or the recipient is no longer the one being waited on. */
    public const NOT_WAITING = 'not_waiting';

    /** The request was decided, or ran out. */
    public const REQUEST_CLOSED = 'request_closed';

    /** The person it is addressed to no longer has the place in the workspace it was sent for. */
    public const NOT_IN_AUDIENCE = 'not_in_audience';

    public function __construct(private InvitationResender $invitations) {}

    /** Why the message must not go out any more, or null when it still may. */
    public function reasonToWithdraw(OutboundMail $mail): ?string
    {
        if ($mail->related_type === null) {
            return null;
        }

        return match ($mail->kind) {
            MailKind::Invitation, MailKind::Reminder => $this->signingMessage($mail),
            MailKind::Otp => $this->recipientAt($mail) === null ? self::ADDRESS_CHANGED : null,
            MailKind::SendRequest => $this->relatedCheck($mail),
            MailKind::AdminFailure => $this->failureNotice($mail),
            // What happened, to the parties it happened to. Nobody's address can change once an
            // agreement is closed, and closing it is what these are about.
            MailKind::Declined, MailKind::Cancelled, MailKind::Expired, MailKind::Completed => null,
        };
    }

    private function signingMessage(OutboundMail $mail): ?string
    {
        $recipient = $this->recipientAt($mail);

        if ($recipient === null) {
            return self::ADDRESS_CHANGED;
        }

        return $this->invitations->isResendable($recipient) ? null : self::NOT_WAITING;
    }

    /** The recipient the message is for, read afresh, if it is addressed to them still. */
    private function recipientAt(OutboundMail $mail): ?EnvelopeRecipient
    {
        $recipient = EnvelopeRecipient::query()->with('envelope')->find($mail->related_id);

        return $recipient !== null && self::sameAddress($recipient->email, $mail->to_email) ? $recipient : null;
    }

    private function relatedCheck(OutboundMail $mail): ?string
    {
        $related = $mail->related()->first();

        return match (true) {
            $related === null => self::REQUEST_CLOSED,
            $related instanceof ChecksQueuedMail => $related->reasonToWithdrawMailTo($mail->to_email),
            default => null,
        };
    }

    private function failureNotice(OutboundMail $mail): ?string
    {
        $envelope = Envelope::query()->with('workspace')->find($mail->related_id);

        foreach ($envelope === null ? [] : EnvelopeAudience::owners($envelope) as $owner) {
            if (self::sameAddress($owner->email, $mail->to_email)) {
                return null;
            }
        }

        return self::NOT_IN_AUDIENCE;
    }

    public static function sameAddress(?string $current, string $queued): bool
    {
        return $current !== null && mb_strtolower(trim($current)) === mb_strtolower(trim($queued));
    }
}

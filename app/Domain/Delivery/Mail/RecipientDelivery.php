<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail;

use App\Domain\Delivery\Mail\Feedback\BounceReport;
use Illuminate\Support\Carbon;

/**
 * What is known about the last signing message a recipient was sent: their invitation or
 * their latest reminder, whichever is newer.
 *
 * A projection for the sender's pages, read by RecipientDeliveryReader. It answers "did my
 * counterparty get the link?", which the signing state cannot: a recipient is `active` whether
 * the invitation reached them or bounced (docs/delivery/mail.md, "Signing never depends on any
 * of this").
 *
 * `needsAttention` is the in-app alert. It is true while the latest signing message to this
 * recipient bounced, was reported as spam, or was given up on, the recipient is still the one
 * being waited on, and the address it went to is still theirs. It clears by itself when any of
 * those stops being true: a resend that is delivered, a corrected address, the recipient
 * signing anyway, or the agreement closing.
 */
final readonly class RecipientDelivery
{
    public function __construct(
        public MailKind $kind,
        public MailState $state,
        public ?Carbon $at,
        public ?BounceReport $bounce,
        public bool $needsAttention,
        public bool $sentToCurrentAddress,
    ) {}

    /**
     * @return array{kind: string, state: string, at: string|null, bounce: array{type: string, sub_type: string|null, message: string|null}|null, needs_attention: bool}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'state' => $this->state->value,
            'at' => $this->at?->toIso8601String(),
            'bounce' => $this->bounce?->toArray(),
            'needs_attention' => $this->needsAttention,
        ];
    }

    public static function isUndelivered(MailState $state): bool
    {
        return in_array($state, [MailState::Bounced, MailState::Complained, MailState::Failed], true);
    }
}

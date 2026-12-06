<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail\Feedback;

use App\Domain\Delivery\Events\RecipientBouncePublisher;
use App\Domain\Delivery\Mail\MailErrorRedactor;
use App\Domain\Delivery\Mail\MailEventSource;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\MessageId;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Mail\Models\OutboundMailEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies one piece of provider feedback: finds the message it is about, records the claim,
 * and moves the state if the claim outranks what is already known.
 *
 * This is the only writer of `delivered`, `bounced`, and `complained`. The application
 * cannot reach those states on its own, which is the point: `sent_to_provider` is a
 * statement about a transport conversation, and only a provider can tell us what a mailbox
 * did afterwards.
 *
 * Matching is by Message-ID and nothing else. An address would be the obvious alternative
 * and is the wrong one — the same recipient can hold several open invitations, and marking
 * the wrong one bounced would tell a sender their counterparty is unreachable when the
 * message that failed was a different agreement's reminder.
 *
 * A Message-ID with no row is recorded as an orphan rather than dropped, but only when the
 * event is a failure (it would have made the message `bounced` or `complained`). Feedback
 * about messages this deployment never sent is normal (a restored database, a shared
 * sending domain, a webhook pointed at the wrong environment), and a silent 200 would make a
 * misconfigured provider indistinguishable from a quiet one. A failure is the signal worth
 * keeping. Everything else is discarded when unmatched: a provider account shared with other
 * applications posts a `delivered` for each of their messages, and nothing here can ever act
 * on one without a row, so storing them would only grow the table with other people's mail.
 *
 * Out-of-order and duplicate webhooks are expected. Providers retry, and a `delivered` can
 * arrive after the `bounce` that superseded it, so ordering is decided by
 * MailState::supersedes() rather than by arrival time.
 *
 * A bounce on a signing invitation or reminder is also a webhook event,
 * `signing_request.recipient.email_bounced`, written by RecipientBouncePublisher in the same
 * transaction as the event row and the state change. One is published per bounce *report*,
 * not per state change: a recipient's invitation can bounce soft, then hard, and a reminder
 * can bounce again, and each of those is something a sender may act on. The same report
 * delivered twice (a provider retry: same message, same event, same instant) is recorded and
 * published once.
 */
final class MailFeedbackRecorder
{
    public function __construct(
        private readonly MailErrorRedactor $redactor,
        private readonly RecipientBouncePublisher $bounces,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  The provider body; redacted here, not by the caller.
     * @param  list<string|null>  $alternateMessageIds  Other spellings the same message may be
     *                                                  known by, tried in order after
     *                                                  `$messageId`. SES needs this: its
     *                                                  `mail.messageId` and the RFC 5322
     *                                                  `Message-ID` header are two different
     *                                                  identifiers for one message, and which
     *                                                  one this application stored depends on
     *                                                  the transport. See
     *                                                  SesFeedbackProcessor::messageIds().
     * @param  BounceReport|null  $bounce  The provider's classification, when this event is a
     *                                     bounce. Ignored unless `$state` is `bounced`.
     * @return OutboundMailEvent|null Null only when the event matched no message and could not
     *                                have changed one to `bounced` or `complained`, so nothing
     *                                was stored.
     */
    public function record(
        MailEventSource $source,
        string $event,
        ?string $messageId,
        ?MailState $state,
        array $payload = [],
        ?Carbon $occurredAt = null,
        array $alternateMessageIds = [],
        ?BounceReport $bounce = null,
    ): ?OutboundMailEvent {
        $normalized = MessageId::normalize($messageId);
        $redacted = $this->redactor->payload($payload);
        $occurredAt ??= Carbon::now();

        $mail = $this->match($normalized, $alternateMessageIds);

        // The stored identifier is the one that matched, so the event log says which
        // spelling this deployment actually knows the message by. On an orphan it is the
        // provider's primary id, which is the only thing there is to record.
        $normalized = $mail?->message_id ?? $normalized;

        if ($mail === null) {
            if (! $this->isFailure($state)) {
                return null;
            }

            return OutboundMailEvent::create([
                'outbound_mail_id' => null,
                'source' => $source,
                'event' => $event,
                'message_id' => $normalized,
                // Our own keys first: with `+` the left operand wins, so a provider body
                // that happens to carry an `orphan` field cannot overwrite our verdict on
                // whether this event matched anything.
                'payload' => ['orphan' => true] + $redacted,
                'occurred_at' => $occurredAt,
            ]);
        }

        $bounce = $state === MailState::Bounced ? $this->redacted($bounce) : null;

        return DB::transaction(function () use ($mail, $source, $event, $state, $redacted, $occurredAt, $bounce): OutboundMailEvent {
            // Feedback about one message is applied one report at a time. Two copies of the
            // same report arriving together would otherwise both find no earlier row below and
            // both publish, under different event ids a receiver cannot collapse. The lock
            // also makes the state comparison read the state the other report left.
            /** @var OutboundMail $mail */
            $mail = OutboundMail::query()->lockForUpdate()->findOrFail($mail->getKey());

            // A provider retry repeats the same report: same message, same event, same
            // instant. Checked before this report's own row is written, and only when the
            // provider stamped the event — an unstamped one gets "now" and cannot repeat.
            $repeated = $bounce !== null && $mail->events()
                ->where('event', $event)
                ->where('occurred_at', $occurredAt)
                ->exists();

            $previous = $mail->state;
            $moved = $state !== null && $mail->applyFeedbackState($state, $occurredAt);

            // Same ordering rule as above, and it matters more here: these fields are what
            // an operator reads to tell a duplicate webhook from one this application chose
            // to ignore, and a payload key of the same name must not be able to rewrite them.
            $ours = [
                'state_before' => $previous->value,
                'state_after' => $mail->state->value,
                'state_changed' => $moved,
            ];

            if ($bounce !== null) {
                // Not `bounce`: SES's own body has a `bounce` object, and ours-first would
                // overwrite it rather than sit beside it.
                $ours['bounce_report'] = $bounce->toArray();
            }

            $row = $mail->recordEvent($source, $event, $ours + $redacted, $occurredAt);

            if ($bounce !== null && ! $repeated) {
                $this->bounces->publish($mail, $bounce, $occurredAt);
            }

            return $row;
        });
    }

    /**
     * Whether an event with this mapped state is worth keeping when it matches no message.
     * Only a bounce or a complaint is: a misconfigured webhook shows up as failures nobody
     * can trace, while accepted/delivered (and events that map to no state) are what every
     * other application on a shared provider account produces constantly.
     */
    private function isFailure(?MailState $state): bool
    {
        return $state === MailState::Bounced || $state === MailState::Complained;
    }

    /**
     * The report with the provider's words put through the same redaction as every other
     * provider text this application keeps. A diagnostic line names addresses as often as not
     * — the rejected one, a forwarding target — and the report is both stored on the mail's
     * log and published to a receiver; neither is the place for a third party's address.
     */
    private function redacted(?BounceReport $bounce): ?BounceReport
    {
        if ($bounce === null) {
            return null;
        }

        return $bounce->redactedWith(fn (string $text): string => $this->redactor->text($text));
    }

    /**
     * The first candidate that names a row, or null.
     *
     * Ordered, not "best match": the caller decides which identifier it trusts most, and a
     * later candidate is consulted only because the earlier ones found nothing. Each lookup
     * is an indexed equality on `outbound_mails.message_id`, and the list is two or three
     * entries long, so this is bounded work per webhook.
     *
     * @param  list<string|null>  $alternates
     */
    private function match(?string $primary, array $alternates): ?OutboundMail
    {
        $seen = [];

        foreach ([$primary, ...$alternates] as $candidate) {
            $normalized = is_string($candidate) ? MessageId::normalize($candidate) : $candidate;

            if ($normalized === null || isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;

            $mail = OutboundMail::query()->forMessageId($normalized)->first();

            if ($mail !== null) {
                return $mail;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail;

use App\Domain\Delivery\Mail\Feedback\BounceReport;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Mail\Models\OutboundMailEvent;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Illuminate\Support\Collection;

/**
 * Reads RecipientDelivery for the sender's pages.
 *
 * Bounded work on both paths: one query for the signing messages of the recipients asked
 * about, one for the feedback rows of the latest message each, and nothing per recipient.
 *
 * Read-only. Nothing here moves a mail state or a signing state; the provider feedback
 * endpoints are the only writers of `bounced` (docs/delivery/mail.md).
 */
final class RecipientDeliveryReader
{
    /** The two kinds that ask a recipient to act, and so the two whose fate a sender needs. */
    public const SIGNING_KINDS = [MailKind::Invitation, MailKind::Reminder];

    /** How far back the workspace-wide alert looks. An older failure is history, not news. */
    public const ATTENTION_WINDOW_DAYS = 30;

    /** At most this many rows in the workspace-wide alert; the agreement page has the rest. */
    public const ATTENTION_LIMIT = 20;

    /**
     * The latest signing message for each recipient of this envelope, keyed by the
     * recipient's public id. A recipient who has never been sent one is absent.
     *
     * @return array<string, RecipientDelivery>
     */
    public function forEnvelope(Envelope $envelope): array
    {
        $envelope->loadMissing('recipients');

        return $this->forRecipients($envelope, array_values($envelope->recipients->all()));
    }

    /**
     * Recipients in this workspace whose latest signing message needs the sender's attention,
     * newest first.
     *
     * @return list<array{envelope: Envelope, recipient: EnvelopeRecipient, delivery: RecipientDelivery}>
     */
    public function needingAttention(Workspace $workspace, int $limit = self::ATTENTION_LIMIT): array
    {
        // Candidates: recent undelivered signing messages in this workspace. Bounded twice —
        // by the window and by a cap — so a workspace with years of history costs the same as
        // a new one.
        $recipientIds = OutboundMail::query()
            ->where('workspace_id', $workspace->getKey())
            ->whereIn('kind', array_map(static fn (MailKind $kind): string => $kind->value, self::SIGNING_KINDS))
            ->whereIn('state', [MailState::Bounced->value, MailState::Complained->value, MailState::Failed->value])
            ->where('related_type', (new EnvelopeRecipient)->getMorphClass())
            ->where('created_at', '>=', now()->subDays(self::ATTENTION_WINDOW_DAYS))
            ->orderByDesc('id')
            ->limit(200)
            ->pluck('related_id')
            ->unique()
            ->values()
            ->all();

        if ($recipientIds === []) {
            return [];
        }

        $recipients = EnvelopeRecipient::query()
            ->with('envelope')
            ->whereIn('id', $recipientIds)
            ->where('state', RecipientState::Active->value)
            ->whereHas('envelope', function ($query) use ($workspace): void {
                $query->where('workspace_id', $workspace->getKey())
                    ->whereIn('state', [EnvelopeState::Sent->value, EnvelopeState::InProgress->value]);
            })
            ->get();

        $byEnvelope = $recipients->groupBy('envelope_id');
        $rows = [];

        foreach ($byEnvelope as $group) {
            /** @var Collection<int, EnvelopeRecipient> $group */
            $envelope = $group->first()?->envelope;

            if ($envelope === null) {
                continue;
            }

            foreach ($this->forRecipients($envelope, array_values($group->all())) as $publicId => $delivery) {
                if (! $delivery->needsAttention) {
                    continue;
                }

                $rows[] = [
                    'envelope' => $envelope,
                    'recipient' => $group->firstWhere('public_id', $publicId),
                    'delivery' => $delivery,
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => ($b['delivery']->at?->getTimestamp() ?? 0) <=> ($a['delivery']->at?->getTimestamp() ?? 0));

        return array_slice($rows, 0, $limit);
    }

    /**
     * @param  list<EnvelopeRecipient>  $recipients
     * @return array<string, RecipientDelivery>
     */
    private function forRecipients(Envelope $envelope, array $recipients): array
    {
        if ($recipients === []) {
            return [];
        }

        $byId = [];
        foreach ($recipients as $recipient) {
            $byId[(string) $recipient->getKey()] = $recipient;
        }

        /** @var array<string, OutboundMail> $latest */
        $latest = [];

        $mails = OutboundMail::query()
            ->whereIn('kind', array_map(static fn (MailKind $kind): string => $kind->value, self::SIGNING_KINDS))
            ->where('related_type', (new EnvelopeRecipient)->getMorphClass())
            ->whereIn('related_id', array_map('strval', array_keys($byId)))
            ->orderByDesc('id')
            ->get(['id', 'kind', 'state', 'state_changed_at', 'created_at', 'to_email', 'related_id']);

        foreach ($mails as $mail) {
            $latest[(string) $mail->related_id] ??= $mail;
        }

        $bounces = $this->bounceReports(array_values(array_map(
            static fn (OutboundMail $mail): int => (int) $mail->getKey(),
            array_filter($latest, static fn (OutboundMail $mail): bool => $mail->state === MailState::Bounced),
        )));

        $open = in_array($envelope->state, [EnvelopeState::Sent, EnvelopeState::InProgress], true);
        $deliveries = [];

        foreach ($latest as $recipientId => $mail) {
            $recipient = $byId[$recipientId] ?? null;

            if ($recipient === null) {
                continue;
            }

            $current = is_string($recipient->email)
                && $recipient->email !== ''
                && mb_strtolower(trim($recipient->email)) === mb_strtolower(trim((string) $mail->to_email));

            $deliveries[$recipient->public_id] = new RecipientDelivery(
                kind: $mail->kind,
                state: $mail->state,
                at: $mail->state_changed_at ?? $mail->created_at,
                bounce: $bounces[(int) $mail->getKey()] ?? null,
                needsAttention: $open
                    && $current
                    && $recipient->state === RecipientState::Active
                    && RecipientDelivery::isUndelivered($mail->state),
                sentToCurrentAddress: $current,
            );
        }

        return $deliveries;
    }

    /**
     * The latest bounce classification recorded on each of these messages.
     *
     * @param  list<int>  $mailIds
     * @return array<int, BounceReport>
     */
    private function bounceReports(array $mailIds): array
    {
        if ($mailIds === []) {
            return [];
        }

        $reports = [];

        $events = OutboundMailEvent::query()
            ->whereIn('outbound_mail_id', $mailIds)
            ->whereIn('source', [MailEventSource::Brevo->value, MailEventSource::Ses->value])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get(['id', 'outbound_mail_id', 'payload', 'occurred_at']);

        foreach ($events as $event) {
            $mailId = (int) $event->outbound_mail_id;

            if (isset($reports[$mailId])) {
                continue;
            }

            $payload = is_array($event->payload) ? $event->payload : [];
            $report = BounceReport::fromArray($payload['bounce_report'] ?? null);

            if ($report !== null) {
                $reports[$mailId] = $report;
            }
        }

        return $reports;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\Firma;

use App\Domain\Delivery\Events\Exceptions\InvitationResendRefused;
use App\Domain\Delivery\Events\InvitationResender;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `POST /signing-requests/{id}/resend`: upstream's route, onto the native "Resend invitation".
 *
 * Each named recipient gets exactly what a sender's "Resend invitation" gives them
 * ({@see InvitationResender}): a fresh signing link, the previous one revoked, and a new
 * invitation message. Nothing in the signing state machine moves.
 *
 * All or nothing, as upstream's is: every refusal is decided before any message is written,
 * and the messages are written in one transaction under the envelope's lock, so a request
 * naming two recipients where the second is refused writes to neither. The order of checks
 * is upstream's: the request's own state first (`not_sent`, the three ended tokens,
 * `already_finished`), then the recipients (`recipients_already_signed`, then
 * `invalid_signing_order`).
 *
 * Two refusals upstream does not have:
 *
 * - `custom_message` is `501`. The invitation's wording is this service's, and a message
 *   accepted and not delivered is the successful no-op AGENTS.md forbids.
 * - `429 too_soon` inside the resend cooldown, with `Retry-After`. The cooldown is what keeps
 *   a retry loop from mailing a signer once a second; dropping it for the facade would let an
 *   integration do what the sender's own button cannot.
 */
final readonly class SigningRequestResend
{
    public function __construct(private InvitationResender $resender) {}

    /**
     * @param  list<string>  $recipientIds  Public recipient ids, as `GET /users` reports them.
     * @return list<EnvelopeRecipient> The recipients written to, in the order they were named.
     *
     * @throws FirmaException
     */
    public function resend(Envelope $envelope, array $recipientIds, ?string $customMessage, ServiceCredential $credential): array
    {
        if ($customMessage !== null) {
            throw FirmaException::unsupported(
                'custom_message',
                'A custom message on a resend is not implemented: the invitation is sent in this service\'s own words. '
                .'Resend without one.',
            );
        }

        $actor = AuditActor::system('compat.firma credential '.$credential->prefix);

        return DB::transaction(function () use ($envelope, $recipientIds, $actor): array {
            /** @var Envelope $locked */
            $locked = Envelope::query()->lockForUpdate()->findOrFail($envelope->getKey());
            $recipients = $locked->recipients()->get();

            $this->assertOpen($locked);
            $named = $this->named($recipients, $recipientIds);
            $this->assertWaitingOn($named, $recipients);

            foreach ($named as $recipient) {
                try {
                    $this->resender->resend($recipient, $actor);
                } catch (InvitationResendRefused $refused) {
                    // The checks above are this request's own and run under the same lock, so
                    // only the cooldown is expected here. The other two are kept honest anyway.
                    throw match ($refused->reason) {
                        InvitationResendRefused::TOO_SOON => FirmaException::resendRefused(
                            FirmaErrorCode::TooSoon,
                            $refused->getMessage(),
                            [
                                'retry_after' => $refused->retryAfterSeconds,
                                'recipient' => self::describe($recipient, $recipients),
                            ],
                            ['Retry-After' => (string) $refused->retryAfterSeconds],
                        ),
                        InvitationResendRefused::NOT_OPEN => FirmaException::resendRefused(
                            FirmaErrorCode::InvalidState,
                            $refused->getMessage(),
                        ),
                        default => FirmaException::resendRefused(
                            FirmaErrorCode::InvalidSigningOrder,
                            $refused->getMessage(),
                            ['current_order' => self::currentOrder($recipients), 'invalid_recipients' => [self::describe($recipient, $recipients)]],
                        ),
                    };
                }
            }

            return $named;
        });
    }

    /**
     * @throws FirmaException
     */
    private function assertOpen(Envelope $envelope): void
    {
        $code = match ($envelope->state) {
            EnvelopeState::Draft => FirmaErrorCode::NotSent,
            EnvelopeState::Cancelled => FirmaErrorCode::AlreadyCancelled,
            EnvelopeState::Declined => FirmaErrorCode::Declined,
            EnvelopeState::Expired => FirmaErrorCode::Expired,
            EnvelopeState::Finalizing, EnvelopeState::Completed, EnvelopeState::FinalizationFailed => FirmaErrorCode::AlreadyFinished,
            EnvelopeState::Sent, EnvelopeState::InProgress => null,
        };

        // Between the deadline and the expiry sweep the envelope still reads `sent`, and the
        // state machine already refuses an acceptance; an invitation then would be to
        // something that cannot be signed.
        if ($code === null && $envelope->expires_at !== null && ! $envelope->expires_at->isFuture()) {
            $code = FirmaErrorCode::Expired;
        }

        if ($code !== null) {
            throw FirmaException::resendRefused(
                $code,
                match ($code) {
                    FirmaErrorCode::NotSent => 'This signing request has not been sent, so there is no invitation to resend.',
                    FirmaErrorCode::AlreadyFinished => 'Everyone has signed this signing request, so there is no invitation to resend.',
                    default => 'This signing request is no longer out for signature, so there is no invitation to resend.',
                },
                ['from' => $envelope->state->value],
            );
        }
    }

    /**
     * The recipients the request names, in its order. An id that is not a party to this
     * request is the one 404 this surface documents, naming the kind and never the id.
     *
     * @param  Collection<int, EnvelopeRecipient>  $recipients
     * @param  list<string>  $recipientIds
     * @return list<EnvelopeRecipient>
     *
     * @throws FirmaException
     */
    private function named(Collection $recipients, array $recipientIds): array
    {
        $byId = $recipients->keyBy('public_id');
        $named = [];

        foreach ($recipientIds as $id) {
            $recipient = $byId->get($id);

            if (! $recipient instanceof EnvelopeRecipient) {
                throw FirmaException::notFound('recipient on this signing request');
            }

            $named[] = $recipient;
        }

        return $named;
    }

    /**
     * @param  list<EnvelopeRecipient>  $named
     * @param  Collection<int, EnvelopeRecipient>  $recipients
     *
     * @throws FirmaException
     */
    private function assertWaitingOn(array $named, Collection $recipients): void
    {
        $signed = array_values(array_filter($named, static fn (EnvelopeRecipient $r): bool => $r->state === RecipientState::Signed));

        if ($signed !== []) {
            throw FirmaException::resendRefused(
                FirmaErrorCode::RecipientsAlreadySigned,
                'A recipient named here has already signed, so there is nothing to resend to them. Nothing was sent.',
                [
                    'current_order' => self::currentOrder($recipients),
                    'invalid_recipients' => array_map(static fn (EnvelopeRecipient $r): array => self::describe($r, $recipients), $signed),
                ],
            );
        }

        // Waited on: active, already invited, and a party who acts. A later stage, a copy
        // recipient, or anyone never invited is outside the current signing order; writing to
        // a later signer early would disclose the agreement before the sender's order reached
        // them.
        $outOfOrder = array_values(array_filter($named, static fn (EnvelopeRecipient $r): bool => $r->state !== RecipientState::Active
            || $r->invited_at === null
            || $r->designation === RecipientDesignation::Cc));

        if ($outOfOrder !== []) {
            throw FirmaException::resendRefused(
                FirmaErrorCode::InvalidSigningOrder,
                'A recipient named here is not one the signing request is waiting on now. Nothing was sent.',
                [
                    'current_order' => self::currentOrder($recipients),
                    'invalid_recipients' => array_map(static fn (EnvelopeRecipient $r): array => self::describe($r, $recipients), $outOfOrder),
                ],
            );
        }
    }

    /**
     * The stage being waited on, as upstream's `details.current_order` reports it; null when
     * nobody is.
     *
     * @param  Collection<int, EnvelopeRecipient>  $recipients
     */
    private static function currentOrder(Collection $recipients): ?int
    {
        $waiting = $recipients
            ->filter(static fn (EnvelopeRecipient $r): bool => $r->state === RecipientState::Active && $r->designation !== RecipientDesignation::Cc)
            ->map(static fn (EnvelopeRecipient $r): int => $r->order_index);

        $min = $waiting->min();

        return is_int($min) ? $min : null;
    }

    /**
     * @param  Collection<int, EnvelopeRecipient>  $recipients
     * @return array{id: string, email: string|null, order: int}
     */
    private static function describe(EnvelopeRecipient $recipient, Collection $recipients): array
    {
        return [
            'id' => (string) $recipient->public_id,
            'email' => $recipient->email,
            'order' => FirmaProfile::orderOf($recipient, $recipients),
        ];
    }
}

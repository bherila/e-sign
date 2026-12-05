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

/**
 * `POST /signing-requests/{id}/resend`: upstream's route, onto the native "Resend invitation".
 *
 * Each named recipient gets exactly what a sender's "Resend invitation" gives them
 * ({@see InvitationResender}): a fresh signing link, the previous one revoked, and a new
 * invitation message. Nothing in the signing state machine moves.
 *
 * All or nothing, as upstream's is. That and every eligibility rule belong to
 * {@see InvitationResender::resendAll()}, the same service behind the sender's button; this class
 * only resolves upstream's ids and translates the service's refusals into upstream's tokens.
 * The order of checks is upstream's: the request's own state first (`not_sent`, the three ended
 * tokens, `already_finished`), then the recipients (`recipients_already_signed`, then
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

        $recipients = $envelope->recipients()->get();
        $named = $this->named($recipients, $recipientIds);

        try {
            $this->resender->resendAll($named, AuditActor::system('compat.firma credential '.$credential->prefix));
        } catch (InvitationResendRefused $refused) {
            throw $this->translate($refused, $envelope, $recipients);
        }

        return $named;
    }

    /**
     * @param  Collection<int, EnvelopeRecipient>  $recipients
     */
    private function translate(InvitationResendRefused $refused, Envelope $envelope, Collection $recipients): FirmaException
    {
        return match ($refused->reason) {
            InvitationResendRefused::NOT_OPEN => $this->notOpen($refused->envelopeState ?? $envelope->state),
            InvitationResendRefused::TOO_SOON => FirmaException::resendRefused(
                FirmaErrorCode::TooSoon,
                $refused->getMessage(),
                [
                    'retry_after' => $refused->retryAfterSeconds,
                    'recipient' => isset($refused->recipients[0]) ? self::describe($refused->recipients[0], $recipients) : null,
                ],
                ['Retry-After' => (string) $refused->retryAfterSeconds],
            ),
            default => $this->notWaiting($refused->recipients, $recipients),
        };
    }

    private function notOpen(EnvelopeState $state): FirmaException
    {
        $code = match ($state) {
            EnvelopeState::Draft => FirmaErrorCode::NotSent,
            EnvelopeState::Cancelled => FirmaErrorCode::AlreadyCancelled,
            EnvelopeState::Declined => FirmaErrorCode::Declined,
            EnvelopeState::Finalizing, EnvelopeState::Completed, EnvelopeState::FinalizationFailed => FirmaErrorCode::AlreadyFinished,
            // Still reading `sent` or `in_progress` and refused anyway: the deadline has passed
            // and the expiry sweep has not run yet.
            EnvelopeState::Expired, EnvelopeState::Sent, EnvelopeState::InProgress => FirmaErrorCode::Expired,
        };

        return FirmaException::resendRefused(
            $code,
            match ($code) {
                FirmaErrorCode::NotSent => 'This signing request has not been sent, so there is no invitation to resend.',
                FirmaErrorCode::AlreadyFinished => 'Everyone has signed this signing request, so there is no invitation to resend.',
                default => 'This signing request is no longer out for signature, so there is no invitation to resend.',
            },
            ['from' => $state->value],
        );
    }

    /**
     * Upstream splits what the service calls "not waiting on" in two: anyone who has signed
     * is `recipients_already_signed`, and takes precedence; anyone else (a later stage, a copy
     * recipient, never invited) is `invalid_signing_order`.
     *
     * @param  list<EnvelopeRecipient>  $refused
     * @param  Collection<int, EnvelopeRecipient>  $recipients
     */
    private function notWaiting(array $refused, Collection $recipients): FirmaException
    {
        $signed = array_values(array_filter($refused, static fn (EnvelopeRecipient $r): bool => $r->state === RecipientState::Signed));
        $invalid = $signed !== [] ? $signed : $refused;

        return FirmaException::resendRefused(
            $signed !== [] ? FirmaErrorCode::RecipientsAlreadySigned : FirmaErrorCode::InvalidSigningOrder,
            $signed !== []
                ? 'A recipient named here has already signed, so there is nothing to resend to them. Nothing was sent.'
                : 'A recipient named here is not one the signing request is waiting on now. Nothing was sent.',
            [
                'current_order' => self::currentOrder($recipients),
                'invalid_recipients' => array_map(static fn (EnvelopeRecipient $r): array => self::describe($r, $recipients), $invalid),
            ],
        );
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

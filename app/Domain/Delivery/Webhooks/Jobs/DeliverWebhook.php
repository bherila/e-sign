<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Webhooks\Jobs;

use App\Domain\Delivery\Outbound\Exceptions\DestinationRefusedException;
use App\Domain\Delivery\Relay\RelayLease;
use App\Domain\Delivery\Webhooks\DeliveryState;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\TextRedactor;
use App\Domain\Delivery\Webhooks\WebhookDispatcher;
use App\Domain\Delivery\Webhooks\WebhookSigner;
use App\Domain\Delivery\Webhooks\WebhookTransport;
use App\Domain\Evidence\Retention\RestoreDrill;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;

/**
 * One attempt to deliver one event to one endpoint.
 *
 * Retries are scheduled by this job as new attempt rows, not by the queue
 * worker: `$tries = 1` on purpose. Queue-level retries would re-run an attempt
 * that already recorded its outcome, producing a duplicate POST with no row to
 * show for it and no way to reason about the schedule.
 *
 * Nothing here logs a secret. The signing secrets never leave the header they
 * are computed into, and every string that comes back from the receiver — body
 * excerpt and transport error alike — goes through the redactor before it is
 * stored, because a receiver's error page routinely echoes the request headers
 * it did not like.
 *
 * **One job may not be the only job.** The relay (`esign:delivery:relay`)
 * dispatches an attempt again once its lease runs out, so a job that was merely
 * slow can meet a second copy of itself. Before it sends, the job claims the
 * row with a compare-and-swap on `claimed_at`; the loser returns without a
 * request. And it records an outcome and creates the next attempt in one
 * transaction, so a crash between the two leaves the attempt open for the relay
 * rather than failed with a retry that was never written.
 */
final class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * Retries are this job's own business; see the class docblock.
     */
    public int $tries = 1;

    public function __construct(public readonly int $webhookDeliveryId) {}

    public function handle(
        WebhookTransport $transport,
        WebhookDispatcher $dispatcher,
        WebhookSigner $signer,
        TextRedactor $redactor,
        RestoreDrill $restoreDrill,
    ): void {
        // Before anything, including before the row is loaded. A restored copy holds
        // deliveries that were queued in the instance it was copied from, aimed at that
        // instance's consumers; the dispatcher's guard cannot see those because it never ran
        // for them. Throwing leaves the row `pending` and the job visibly failed, which is
        // what an operator who started a worker in a drill environment needs to see.
        $restoreDrill->assertNotDrilling('to deliver a webhook');

        $delivery = WebhookDelivery::query()->with(['event', 'endpoint'])->find($this->webhookDeliveryId);

        // A row that is already settled has been handled: a duplicate job
        // delivery must not produce a second POST.
        if ($delivery === null || $delivery->state !== DeliveryState::Pending) {
            return;
        }

        // Another copy of this job is mid-attempt. It will record the outcome.
        $claim = $this->claim($delivery);

        if ($claim === null) {
            return;
        }

        $endpoint = $delivery->endpoint;
        $event = $delivery->event;

        if (! $endpoint->isEnabled()) {
            $this->settle(
                $delivery,
                $claim,
                DeliveryState::Failed,
                error: 'The endpoint was disabled before this attempt ran; nothing was sent.',
            );

            return;
        }

        $config = $this->config();
        $timestamp = CarbonImmutable::now()->getTimestamp();
        $body = $event->canonical_body;
        $secrets = $endpoint->signingSecrets();

        try {
            $destination = $transport->validate($endpoint->url);
        } catch (DestinationRefusedException $refusal) {
            // Configuration, not weather: retrying cannot make the destination
            // acceptable, so the streak advances immediately.
            //
            // Through the redactor like every other stored string, even though this message
            // interpolates only a filtered host, a scheme, and a resolved address. Uniformity
            // is the point: it is the one path that skipped the control-character strip and
            // the length cap (docs/security/review-2026-09.md finding D-8).
            DB::transaction(function () use ($delivery, $claim, $dispatcher, $endpoint, $redactor, $refusal, $secrets, $config): void {
                $settled = $this->settle($delivery, $claim, DeliveryState::Failed, error: $redactor->redact(
                    $refusal->getMessage(),
                    $secrets,
                    (int) $config['response_excerpt_bytes'],
                ));

                if ($settled) {
                    $dispatcher->registerFailure($endpoint);
                }
            });

            return;
        }

        $headers = $signer->headers($secrets, $timestamp, $body) + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => (string) $config['user_agent'],
            // Documented by the profile: the event type and the per-attempt id.
            'X-Firma-Event' => $event->event_name,
            'X-Firma-Delivery' => $delivery->public_id,
            // Our documented extensions: the logical event identity, stable
            // across every retry and replay, and which attempt this is.
            'X-Esign-Event-Id' => $event->public_id,
            'X-Esign-Attempt' => (string) $delivery->attempt,
        ];

        try {
            $response = $transport->send(
                $destination,
                $headers,
                $body,
                (int) $config['timeout'],
                (int) $config['connect_timeout'],
            );
        } catch (ConnectionException $exception) {
            // A timeout or a connection dropped mid-response. The receiver may
            // well have processed the event; we cannot know, which is exactly
            // why the event id is stable and deduplication is the receiver's job.
            $this->retryOrGiveUp(
                $delivery,
                $claim,
                $dispatcher,
                $timestamp,
                status: null,
                excerpt: null,
                error: 'The endpoint did not answer: '.$redactor->redact(
                    $exception->getMessage(),
                    $secrets,
                    (int) $config['response_excerpt_bytes'],
                ),
            );

            return;
        }

        $excerpt = $redactor->redact($response->body(), $secrets, (int) $config['response_excerpt_bytes']);

        if ($response->successful()) {
            DB::transaction(function () use ($delivery, $claim, $dispatcher, $endpoint, $timestamp, $response, $excerpt): void {
                $settled = $this->settle(
                    $delivery,
                    $claim,
                    DeliveryState::Succeeded,
                    signatureTimestamp: $timestamp,
                    status: $response->status(),
                    excerpt: $excerpt,
                );

                if ($settled) {
                    $dispatcher->registerSuccess($endpoint);
                }
            });

            return;
        }

        if (! $this->isRetryable($response)) {
            // A 4xx that is not 408 or 429 is the receiver saying the request
            // itself is wrong — a bad path, a rejected signature, a payload it
            // will not accept. Repeating it unchanged for two days cannot help,
            // so we stop and let the streak disable the endpoint. Replay is the
            // supported way back once the receiver is fixed.
            DB::transaction(function () use ($delivery, $claim, $dispatcher, $endpoint, $timestamp, $response, $excerpt): void {
                $settled = $this->settle(
                    $delivery,
                    $claim,
                    DeliveryState::Failed,
                    signatureTimestamp: $timestamp,
                    status: $response->status(),
                    excerpt: $excerpt,
                    error: 'HTTP '.$response->status().' is not retryable; no further attempt will be made.',
                );

                if ($settled) {
                    $dispatcher->registerFailure($endpoint);
                }
            });

            return;
        }

        $this->retryOrGiveUp(
            $delivery,
            $claim,
            $dispatcher,
            $timestamp,
            status: $response->status(),
            excerpt: $excerpt,
            error: 'The endpoint answered HTTP '.$response->status().'.',
        );
    }

    /**
     * 2xx is success; 408 and 429 are the receiver asking for later; 5xx is the
     * receiver being broken right now. Everything else in 4xx is our request.
     */
    private function isRetryable(Response $response): bool
    {
        return $response->serverError()
            || in_array($response->status(), [408, 429], true);
    }

    /**
     * Record a failed attempt and, when the schedule allows, its successor.
     *
     * One transaction: the attempt becomes `failed` with a `next_attempt_at` only
     * if the attempt that `next_attempt_at` promises is written with it. A crash
     * in between rolls both back, the attempt stays `pending` and claimed, and
     * once the claim's lease runs out the relay dispatches it again. The cost is
     * one repeated request, which the stable event id makes harmless; the
     * alternative was an attempt that promised a retry nobody would ever make.
     */
    private function retryOrGiveUp(
        WebhookDelivery $delivery,
        CarbonImmutable $claim,
        WebhookDispatcher $dispatcher,
        int $signatureTimestamp,
        ?int $status,
        ?string $excerpt,
        string $error,
    ): void {
        $dueAt = $dispatcher->nextAttemptAt($delivery->attempt);

        DB::transaction(function () use ($delivery, $claim, $dispatcher, $signatureTimestamp, $status, $excerpt, $error, $dueAt): void {
            $settled = $this->settle(
                $delivery,
                $claim,
                $dueAt === null ? DeliveryState::Exhausted : DeliveryState::Failed,
                signatureTimestamp: $signatureTimestamp,
                status: $status,
                excerpt: $excerpt,
                error: $error,
                nextAttemptAt: $dueAt,
            );

            // Another worker took this attempt over and settled it: its outcome stands.
            if (! $settled) {
                return;
            }

            if ($dueAt === null) {
                $dispatcher->registerFailure($delivery->endpoint);

                return;
            }

            $dispatcher->queueRetry($delivery, $dueAt);
        });
    }

    /**
     * Take this attempt, or learn that a live copy of this job already has.
     *
     * A conditional update rather than a read: two workers holding the same
     * pending row would both read it as unclaimed. A claim older than the lease
     * belongs to a worker that died mid-attempt, and is taken over.
     */
    private function claim(WebhookDelivery $delivery): ?CarbonImmutable
    {
        $now = CarbonImmutable::now();

        $claimed = WebhookDelivery::query()
            ->whereKey($delivery->getKey())
            ->where('state', DeliveryState::Pending->value)
            ->where(fn ($query) => $query
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<=', RelayLease::cutoff($now)))
            ->toBase()
            ->update(['claimed_at' => $now, 'lease_expires_at' => RelayLease::from($now)]);

        // Read back as stored, so settlement compares against exactly what the row holds.
        return $claimed === 1
            ? CarbonImmutable::parse($now->toDateTimeString())
            : null;
    }

    /**
     * Record this attempt's outcome, if the attempt is still this worker's.
     *
     * A worker that stalled past its lease can be replaced by a relay dispatch that claims
     * the row afresh and settles it. When the stalled worker resumes, its outcome must not
     * overwrite the replacement's, and its follow-ups (the endpoint's streak, a retry) must
     * not run. So the write is conditional on the row still being `pending` under the claim
     * this worker took; the claim's timestamp is its token, since a takeover only happens a
     * full lease after the claim it replaces. Returns whether the outcome was recorded.
     */
    private function settle(
        WebhookDelivery $delivery,
        CarbonImmutable $claim,
        DeliveryState $state,
        ?int $signatureTimestamp = null,
        ?int $status = null,
        ?string $excerpt = null,
        ?string $error = null,
        ?CarbonImmutable $nextAttemptAt = null,
    ): bool {
        $now = CarbonImmutable::now();
        $outcome = [
            'state' => $state,
            'attempted_at' => $now,
            'signature_timestamp' => $signatureTimestamp,
            'response_status' => $status,
            'response_excerpt' => $excerpt === '' ? null : $excerpt,
            'error' => $error,
            'next_attempt_at' => $nextAttemptAt,
        ];

        $updated = WebhookDelivery::query()
            ->whereKey($delivery->getKey())
            ->where('state', DeliveryState::Pending->value)
            ->where('claimed_at', $claim)
            ->toBase()
            ->update(['state' => $state->value, 'updated_at' => $now] + $outcome);

        if ($updated !== 1) {
            return false;
        }

        $delivery->forceFill($outcome + ['updated_at' => $now]);
        $delivery->syncOriginal();

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        /** @var array<string, mixed> $config */
        $config = config('esign.delivery.webhooks', []);

        return $config + [
            'timeout' => 5,
            'connect_timeout' => 5,
            'user_agent' => 'BWH-eSign-Webhooks/1',
            'response_excerpt_bytes' => 1024,
        ];
    }
}

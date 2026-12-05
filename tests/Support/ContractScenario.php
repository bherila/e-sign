<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Contracts\Lifecycle\EnvelopeLinkRequest;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;

/**
 * Completed envelopes and the contracts they start, built through the real state machine.
 *
 * The scenario's own recording sink is used for the transitions, so completing an envelope here
 * does **not** record a contract by itself; a test that wants one calls {@see contractFor()},
 * and a test about the automatic path resolves the container's sink instead. All data is
 * synthetic (AGENTS.md).
 */
final class ContractScenario
{
    /**
     * An envelope signed by its one signer and marked completed, without a contract.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function completed(SigningScenario $scenario, array $overrides = []): Envelope
    {
        $envelope = $scenario->sent($overrides + ['field_schema' => SigningFixtures::singleSigner()]);

        foreach ($envelope->recipients()->get() as $recipient) {
            $scenario->signAs($envelope, $recipient->refresh());
        }

        $envelope = $envelope->refresh();

        if ($envelope->state !== EnvelopeState::Completed) {
            $scenario->machine()->markCompleted($envelope, 'artifacts/synthetic-'.$envelope->public_id.'.pdf');
        }

        return $envelope->refresh();
    }

    /**
     * An envelope sent against an existing contract and completed, without recording it yet: the
     * draft is linked through the Contracts module exactly as the API and the pages link one, then
     * sent and signed through the real state machine.
     *
     * @param  array<string, mixed>  $link  The `contract` object: `id`, `kind`, `restates`, `effective_date`.
     * @param  array<string, mixed>  $overrides
     */
    public static function completedAgainst(SigningScenario $scenario, array $link, array $overrides = []): Envelope
    {
        $envelope = $scenario->preparedDraft($overrides + ['field_schema' => SigningFixtures::singleSigner()]);

        app(EnvelopeContractLinks::class)->link($envelope, EnvelopeLinkRequest::fromInput($link), AuditActor::system('tests'));

        $scenario->machine()->send($envelope);
        $envelope->refresh();

        foreach ($envelope->recipients()->get() as $recipient) {
            $scenario->signAs($envelope, $recipient->refresh());
        }

        $envelope = $envelope->refresh();

        if ($envelope->state !== EnvelopeState::Completed) {
            $scenario->machine()->markCompleted($envelope, 'artifacts/synthetic-'.$envelope->public_id.'.pdf');
        }

        return $envelope->refresh();
    }

    public static function contractFor(Envelope $envelope): Contract
    {
        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));

        if ($instrument === null) {
            throw new \RuntimeException('The envelope is not completed, so it has no contract.');
        }

        return $instrument->contract()->firstOrFail();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Lifecycle\InstrumentMover;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Evidence\Retention\RecipientEraser;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContractScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * A privacy erasure reaches the contract counterparties copied from the erased signer, and
 * nothing else on the contract.
 */
final class ContractPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_erasing_a_signer_rewrites_their_entry_in_the_contract_counterparties(): void
    {
        $scenario = SigningScenario::create();
        $envelope = ContractScenario::completed($scenario);
        $contract = ContractScenario::contractFor($envelope);
        $recipient = $envelope->recipients()->firstOrFail();
        $previousEmail = (string) $recipient->email;

        $this->assertStringContainsString(mb_strtolower($previousEmail), (string) $contract->counterparty_search);

        $result = app(RecipientEraser::class)->erase($recipient, 'Erasure request', AuditActor::console('test'));

        $contract->refresh();
        $tombstone = RecipientEraser::tombstoneEmail($recipient->public_id);

        $this->assertContains(['name' => RecipientEraser::NAME_TOMBSTONE, 'email' => $tombstone], $contract->counterparties);
        $this->assertStringNotContainsString(mb_strtolower($previousEmail), json_encode($contract->counterparties, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(mb_strtolower($previousEmail), (string) $contract->counterparty_search);
        $this->assertContains('contracts.counterparties', $result['columns']);

        $event = AuditEvent::query()->where('action', RecipientEraser::ERASED)->sole();
        $this->assertContains('contracts.counterparties', $event->payload['erased_columns']);
        $this->assertStringNotContainsString($previousEmail, json_encode($event->payload, JSON_THROW_ON_ERROR));
    }

    /**
     * The backfill loads a chunk of envelopes, recipients included, before it records any of
     * them. An erasure that commits in between finds no contract to scrub, so the recorder must
     * read the recipients itself, inside its own transaction, and never the copy the caller
     * loaded earlier.
     */
    public function test_a_recipient_erased_after_the_envelope_was_loaded_is_not_copied_into_the_contract(): void
    {
        $scenario = SigningScenario::create();
        $envelope = Envelope::query()->with('recipients')->findOrFail(ContractScenario::completed($scenario)->getKey());
        $this->assertSame(0, Contract::query()->count(), 'The scenario must not have recorded the contract yet.');

        $recipient = $envelope->recipients->firstOrFail();
        $previousEmail = (string) $recipient->email;
        app(RecipientEraser::class)->erase(EnvelopeRecipient::query()->findOrFail($recipient->getKey()), 'Erasure request', AuditActor::console('test'));

        // The caller's copy still says what the row said before the erasure.
        $this->assertSame($previousEmail, $envelope->recipients->firstOrFail()->email);

        $contract = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::console('test'))?->contract;

        $this->assertNotNull($contract);
        $this->assertStringNotContainsString(mb_strtolower($previousEmail), mb_strtolower(json_encode($contract->counterparties, JSON_THROW_ON_ERROR)));
        $this->assertStringNotContainsString(mb_strtolower($previousEmail), (string) $contract->refresh()->counterparty_search);
        $this->assertContains(
            ['name' => RecipientEraser::NAME_TOMBSTONE, 'email' => RecipientEraser::tombstoneEmail($recipient->public_id)],
            $contract->counterparties,
        );
    }

    public function test_the_backfill_never_copies_a_recipient_erased_before_it_ran(): void
    {
        $scenario = SigningScenario::create();
        $envelope = ContractScenario::completed($scenario);
        $recipient = $envelope->recipients()->firstOrFail();
        $previousEmail = (string) $recipient->email;
        app(RecipientEraser::class)->erase($recipient, 'Erasure request', AuditActor::console('test'));

        $this->artisan('esign:contracts:backfill')->assertSuccessful();

        $contract = ContractScenario::contractFor($envelope);
        $this->assertStringNotContainsString(mb_strtolower($previousEmail), (string) $contract->counterparty_search);
    }

    public function test_an_erasure_reaches_the_contract_an_instrument_was_moved_out_of(): void
    {
        $scenario = SigningScenario::create();
        $envelope = ContractScenario::completed($scenario);
        $created = ContractScenario::contractFor($envelope);
        $recipient = $envelope->recipients()->firstOrFail();
        $previousEmail = mb_strtolower((string) $recipient->email);

        // The envelope's instrument is moved to another contract; the one it created keeps the
        // counterparties it copied from the envelope.
        $elsewhere = ContractScenario::contractFor(ContractScenario::completed($scenario));
        $instrument = ContractInstrument::query()->where('envelope_id', $envelope->getKey())->sole();
        app(InstrumentMover::class)->move($instrument, $elsewhere, 'Synthetic: filed under the wrong contract', AuditActor::console('test'));
        $this->assertSame($elsewhere->getKey(), $instrument->refresh()->contract_id);
        $this->assertStringContainsString($previousEmail, (string) $created->refresh()->counterparty_search);

        $result = app(RecipientEraser::class)->erase($recipient, 'Erasure request', AuditActor::console('test'));

        $this->assertStringNotContainsString($previousEmail, mb_strtolower(json_encode($created->refresh()->counterparties, JSON_THROW_ON_ERROR)));
        $this->assertStringNotContainsString($previousEmail, (string) $created->counterparty_search);
        $this->assertContains(
            ['name' => RecipientEraser::NAME_TOMBSTONE, 'email' => RecipientEraser::tombstoneEmail($recipient->public_id)],
            $created->counterparties,
        );
        $this->assertContains('contracts.counterparties', $result['columns']);
    }

    public function test_the_same_mailbox_on_an_unrelated_contract_is_left_alone(): void
    {
        $scenario = SigningScenario::create();
        $erased = ContractScenario::completed($scenario);
        $other = ContractScenario::completed($scenario);
        ContractScenario::contractFor($erased);
        $untouched = ContractScenario::contractFor($other);
        $before = $untouched->counterparties;
        $this->assertSame('signer@example.test', $before[0]['email'] ?? null, 'Both contracts must share the mailbox for this test to mean anything.');

        $recipient = $erased->recipients()->firstOrFail();
        app(RecipientEraser::class)->erase($recipient, 'Erasure request', AuditActor::console('test'));

        $this->assertSame($before, $untouched->refresh()->counterparties);
    }

    public function test_an_erasure_on_an_envelope_without_a_contract_names_no_contract_column(): void
    {
        $scenario = SigningScenario::create();
        $envelope = ContractScenario::completed($scenario);

        $result = app(RecipientEraser::class)->erase($envelope->recipients()->firstOrFail(), 'Erasure request', AuditActor::console('test'));

        $this->assertNotContains('contracts.counterparties', $result['columns']);
    }
}

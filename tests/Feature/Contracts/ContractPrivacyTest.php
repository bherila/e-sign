<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Evidence\Retention\RecipientEraser;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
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

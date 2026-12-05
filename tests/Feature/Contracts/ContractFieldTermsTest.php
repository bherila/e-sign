<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\ContractEvent;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Contracts\Lifecycle\EnvelopeLinkRequest;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractNotification;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Terms\FieldValueTerms;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractScenario;
use Tests\Support\NativeApiScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * Template field term roles on completion (issue #230, docs/contracts/README.md, "Terms from
 * signed field values"): the values a signed agreement's role-bearing fields hold are recorded as
 * terms credited to the instrument it became — as an original, or sent against a contract — and
 * nothing about them can keep the document from being attached.
 *
 * The envelopes are built through the real factory and state machine with `field_term_roles` in
 * the snapshot, which is exactly what creating one from a template version copies (that copy is
 * covered by tests/Feature/Preparation/TemplateTermRolesTest.php). All data is synthetic.
 */
final class ContractFieldTermsTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = [
        'start_date' => 'effective_date',
        'end_date' => 'term_end',
        'renews' => 'auto_renew',
        'renewal_months' => 'renewal_term_months',
        'notice_days' => 'notice_period_days',
    ];

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC', 'esign.contracts.expiring_lead_days' => 30]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_completion_records_the_field_values_as_terms_and_the_status_follows(): void
    {
        $envelope = $this->completed(
            sender: ['start_date' => '2026-01-01', 'end_date' => '2026-06-30'],
            signer: ['renews' => false, 'renewal_months' => '12', 'notice_days' => '30 days'],
        );

        $instrument = $this->record($envelope);
        $contract = $instrument->contract()->sole();

        $this->assertSame(InstrumentKind::Original, $instrument->kind);
        $this->assertSame(ContractStatus::Expiring, $contract->status);
        $this->assertSame('2026-06-30', $contract->current_term_end);

        $body = $this->contractJson($contract)
            ->assertJsonPath('status', 'expiring')
            ->assertJsonPath('effective_date', '2026-01-01')
            ->assertJsonPath('terms.effective_date.value', '2026-01-01')
            ->assertJsonPath('terms.effective_date.instrument_id', $instrument->public_id)
            ->assertJsonPath('terms.term_end.value', '2026-06-30')
            ->assertJsonPath('terms.auto_renew.value', false)
            ->assertJsonPath('terms.renewal_term_months.value', 12)
            ->assertJsonPath('terms.notice_period_days.value', 30)
            ->assertJsonPath('terms.termination_effective_date.instrument_id', null)
            ->json();

        // One change, every entry crediting the field it came from.
        $history = $body['term_history'];
        $this->assertCount(5, $history);
        $this->assertCount(1, array_unique(array_column($history, 'change_id')));
        $this->assertEquals(
            array_flip(self::ROLES),
            array_column($history, 'source_field_id', 'field'),
        );
        $this->assertSame(['field_value'], array_values(array_unique(array_column($history, 'source'))));
        $this->assertSame([ContractRecorder::FIELD_VALUES_NOTE], array_values(array_unique(array_column($history, 'note'))));

        $set = AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->sole();
        $this->assertSame(ContractTerm::SOURCE_FIELD_VALUE, $set->payload['source'] ?? null);
        $this->assertSame(0, AuditEvent::query()->where('action', ContractRecorder::TERMS_NOT_APPLIED)->count());

        $entry = $this->historyEntry($contract, 'terms_changed');
        $this->assertStringContainsString('from signed field values', $entry['summary']);
    }

    public function test_empty_unreadable_and_refused_values_are_skipped_audited_and_the_document_is_still_attached(): void
    {
        $envelope = $this->completed(
            // The term would end before it starts; a termination date on an original.
            sender: ['start_date' => '2026-03-01', 'end_date' => '2026-02-01', 'stop_date' => '2026-09-30'],
            // Auto-renew, with a renewal term that is not a number and no notice period at all.
            signer: ['renews' => true, 'renewal_months' => 'a dozen'],
            roles: self::ROLES + ['stop_date' => 'termination_effective_date'],
        );

        $instrument = $this->record($envelope);
        $contract = $instrument->contract()->sole();

        $this->assertSame(1, ContractInstrument::query()->where('envelope_id', $envelope->getKey())->count());
        $this->assertSame(ContractStatus::Active, $contract->status);

        $this->contractJson($contract)
            ->assertJsonPath('terms.effective_date.value', '2026-03-01')
            ->assertJsonPath('terms.term_end.instrument_id', null)
            ->assertJsonPath('terms.auto_renew.instrument_id', null)
            ->assertJsonPath('terms.renewal_term_months.instrument_id', null)
            ->assertJsonPath('terms.notice_period_days.instrument_id', null)
            ->assertJsonPath('terms.termination_effective_date.instrument_id', null)
            ->assertJsonCount(1, 'term_history');

        $refused = AuditEvent::query()->where('action', ContractRecorder::TERMS_NOT_APPLIED)->sole();
        $this->assertSame('field_values', $refused->payload['source'] ?? null);
        $this->assertSame($instrument->public_id, $refused->payload['instrument'] ?? null);
        $this->assertEquals([
            'term_end' => FieldValueTerms::REFUSED,
            'auto_renew' => FieldValueTerms::REFUSED,
            'renewal_term_months' => FieldValueTerms::UNREADABLE,
            'notice_period_days' => FieldValueTerms::NO_VALUE,
            'termination_effective_date' => FieldValueTerms::REFUSED,
        ], array_column($refused->payload['skipped'], 'reason', 'term'));
        $this->assertEquals([
            'term_end' => 'end_date',
            'auto_renew' => 'renews',
            'renewal_term_months' => 'renewal_months',
            'notice_period_days' => 'notice_days',
            'termination_effective_date' => 'stop_date',
        ], $refused->payload['terms']);
        $this->assertStringContainsString('before the contract takes effect', implode(' ', $refused->payload['errors']['term_end']));
        $this->assertStringContainsString('"a dozen"', implode(' ', $refused->payload['errors']['renewal_term_months']));

        $entry = $this->historyEntry($contract, 'terms_not_applied');
        $this->assertStringContainsString('from its signed fields were not recorded', $entry['summary']);
        $this->assertSame('field_values', $entry['details']['source']);
        $this->assertCount(5, $entry['details']['skipped']);
    }

    public function test_an_envelope_without_roles_records_no_terms_and_audits_nothing_more(): void
    {
        $envelope = ContractScenario::completed($this->scenario->signing);

        $contract = $this->record($envelope)->contract()->sole();

        $this->assertSame(0, ContractTerm::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', ContractRecorder::TERMS_NOT_APPLIED)->count());
        $this->assertSame(ContractStatus::Active, $contract->status);
    }

    public function test_an_envelope_sent_against_a_contract_overrides_its_terms_field_by_field(): void
    {
        $original = $this->record($this->completed(
            sender: ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
            signer: ['notice_days' => '60'],
        ));
        $contract = $original->contract()->sole();

        $amendment = $this->record($this->completed(
            sender: ['end_date' => '2027-12-31'],
            signer: ['notice_days' => '90'],
            roles: ['end_date' => 'term_end', 'notice_days' => 'notice_period_days'],
            link: ['id' => $contract->public_id, 'kind' => 'amendment'],
        ));

        $this->assertSame($contract->getKey(), $amendment->contract_id);
        $this->assertSame(InstrumentKind::Amendment, $amendment->kind);
        $this->assertSame('2027-12-31', $contract->refresh()->current_term_end);

        $this->contractJson($contract)
            ->assertJsonPath('terms.effective_date.value', '2026-01-01')
            ->assertJsonPath('terms.effective_date.instrument_id', $original->public_id)
            ->assertJsonPath('terms.term_end.value', '2027-12-31')
            ->assertJsonPath('terms.term_end.instrument_id', $amendment->public_id)
            ->assertJsonPath('terms.notice_period_days.value', 90)
            ->assertJsonPath('terms.notice_period_days.instrument_id', $amendment->public_id)
            ->assertJsonPath('instruments.1.terms.term_end', '2027-12-31');
    }

    public function test_the_effective_date_the_sender_gave_wins_over_a_field_role(): void
    {
        $contract = $this->record($this->completed(
            sender: ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
            signer: [],
        ))->contract()->sole();

        $termination = $this->record($this->completed(
            sender: ['stop_date' => '2026-09-30', 'start_date' => '2026-02-01'],
            signer: ['notice_days' => '10'],
            roles: ['stop_date' => 'termination_effective_date', 'start_date' => 'effective_date', 'notice_days' => 'notice_period_days'],
            link: ['id' => $contract->public_id, 'kind' => 'termination', 'effective_date' => '2026-07-31'],
        ));

        $contract->refresh();
        $this->assertSame('2026-07-31', $contract->terminates_on);
        $this->assertSame('2026-07-31', $termination->effective_at?->toDateString());

        $this->contractJson($contract)
            ->assertJsonPath('terms.termination_effective_date.value', '2026-07-31')
            ->assertJsonPath('terms.termination_effective_date.instrument_id', $termination->public_id)
            ->assertJsonPath('terms.effective_date.value', '2026-01-01')
            // A role the sender said nothing about is still recorded.
            ->assertJsonPath('terms.notice_period_days.value', 10)
            ->assertJsonPath('terms.notice_period_days.instrument_id', $termination->public_id);

        $explicit = ContractTerm::query()->where('field', 'termination_effective_date')->sole();
        $this->assertNull($explicit->source);

        $skipped = $this->notApplied($termination);
        $this->assertNotNull($skipped);
        $this->assertEquals([
            'termination_effective_date' => FieldValueTerms::EXPLICIT_INPUT,
            'effective_date' => FieldValueTerms::EXPLICIT_INPUT,
        ], array_column($skipped->payload['skipped'], 'reason', 'term'));
    }

    public function test_a_termination_sent_without_a_date_takes_it_from_its_field(): void
    {
        $contract = $this->record($this->completed(
            sender: ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
            signer: [],
        ))->contract()->sole();

        $termination = $this->record($this->completed(
            sender: ['stop_date' => '2026-06-30'],
            signer: [],
            roles: ['stop_date' => 'termination_effective_date'],
            link: ['id' => $contract->public_id, 'kind' => 'termination'],
        ));

        $contract->refresh();
        $this->assertSame('2026-06-30', $contract->terminates_on);
        $this->assertSame(ContractStatus::Expiring, $contract->status);
        $this->assertNull($this->notApplied($termination));
    }

    public function test_the_status_is_published_once_after_the_explicit_date_and_the_field_values_are_all_recorded(): void
    {
        // Signed in January, so the termination signed now comes after it in the history.
        $this->travelTo(CarbonImmutable::parse('2026-01-05 12:00:00', 'UTC'));
        $contract = $this->record($this->completed(
            sender: ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
            signer: [],
        ))->contract()->sole();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));

        // The termination date the sender gave alone would make it terminated; the term end its
        // field carries ends it earlier still, so it is expired. Only the final status is sent.
        $this->record($this->completed(
            sender: ['end_date' => '2026-05-30'],
            signer: [],
            roles: ['end_date' => 'term_end'],
            link: ['id' => $contract->public_id, 'kind' => 'termination', 'effective_date' => '2026-06-01'],
        ));

        $this->assertSame(ContractStatus::Expired, $contract->refresh()->status);
        $this->assertSame(
            [ContractEvent::Expired->value],
            ContractNotification::query()->where('contract_id', $contract->getKey())->pluck('event')->all(),
        );
        $this->assertSame(0, OutboxEvent::query()->where('event_name', ContractEvent::Terminated->value)->count());
    }

    public function test_a_value_that_conflicts_with_an_earlier_term_drops_only_itself(): void
    {
        $contract = $this->record($this->completed(
            sender: ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
            signer: [],
        ))->contract()->sole();

        // The amendment's effective date falls after the end the original recorded; the refusal
        // names the end, which the amendment did not carry. Its notice period is unrelated.
        $amendment = $this->record($this->completed(
            sender: ['start_date' => '2027-02-01'],
            signer: ['notice_days' => '45'],
            roles: ['start_date' => 'effective_date', 'notice_days' => 'notice_period_days'],
            link: ['id' => $contract->public_id, 'kind' => 'amendment'],
        ));

        $this->contractJson($contract)
            ->assertJsonPath('terms.effective_date.value', '2026-01-01')
            ->assertJsonPath('terms.notice_period_days.value', 45)
            ->assertJsonPath('terms.notice_period_days.instrument_id', $amendment->public_id);

        $skipped = $this->notApplied($amendment);
        $this->assertNotNull($skipped);
        $this->assertEquals(
            ['effective_date' => FieldValueTerms::REFUSED],
            array_column($skipped->payload['skipped'], 'reason', 'term'),
        );
    }

    public function test_the_backfill_applies_roles_where_an_envelope_has_them_and_changes_nothing_where_it_has_none(): void
    {
        $legacy = ContractScenario::completed($this->scenario->signing, ['title' => 'Synthetic legacy agreement']);
        $withRoles = $this->completed(
            sender: ['start_date' => '2026-02-01', 'end_date' => '2027-01-31'],
            signer: [],
        );

        $this->artisan('esign:contracts:backfill')->assertSuccessful();

        $legacyContract = ContractInstrument::query()->where('envelope_id', $legacy->getKey())->sole()->contract()->sole();
        $rolesContract = ContractInstrument::query()->where('envelope_id', $withRoles->getKey())->sole()->contract()->sole();

        $this->assertSame(0, ContractTerm::query()->where('contract_id', $legacyContract->getKey())->count());
        $this->assertSame('2027-01-31', $rolesContract->current_term_end);
        $this->assertSame('2026-02-01', $rolesContract->effective_date);
        $this->assertSame(2, Contract::query()->count());

        // Running it again changes nothing.
        $terms = ContractTerm::query()->count();
        $this->artisan('esign:contracts:backfill')->assertSuccessful();
        $this->assertSame($terms, ContractTerm::query()->count());
    }

    /**
     * One signer, one required signature, and optional fields for every role: what the sender
     * sets before sending, and what the signer enters before signing.
     *
     * @param  array<string, mixed>  $sender  Values the sender sets on the draft.
     * @param  array<string, mixed>  $signer  Values the signer submits before signing.
     * @param  array<string, string>  $roles
     * @param  array<string, mixed>|null  $link  Send against a contract.
     */
    private function completed(array $sender, array $signer, array $roles = self::ROLES, ?array $link = null): Envelope
    {
        $signing = $this->scenario->signing;
        $envelope = $signing->draft([
            'title' => 'Synthetic services agreement',
            'field_schema' => self::schema(),
            'field_term_roles' => $roles,
        ]);

        if ($sender !== []) {
            $signing->machine()->setSenderValues($envelope, $sender);
        }

        if ($link !== null) {
            app(EnvelopeContractLinks::class)->link($envelope->refresh(), EnvelopeLinkRequest::fromInput($link), AuditActor::system('tests'));
        }

        $signing->machine()->send($envelope->refresh());
        $envelope->refresh();
        $recipient = $envelope->recipients()->sole();

        if ($signer !== []) {
            $signing->machine()->submitValues($recipient, $signer);
        }

        $signing->signAs($envelope->refresh(), $recipient->refresh());
        $envelope->refresh();

        if ($envelope->state !== EnvelopeState::Completed) {
            $signing->machine()->markCompleted($envelope, 'artifacts/synthetic-'.$envelope->public_id.'.pdf');
        }

        return $envelope->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $schema = SigningFixtures::singleSigner();

        foreach ([
            ['start_date', 'agreement_date', 100],
            ['end_date', 'agreement_date', 130],
            ['stop_date', 'agreement_date', 160],
            ['renews', 'checkbox', 190],
            ['renewal_months', 'text', 220],
            ['notice_days', 'text', 250],
        ] as [$id, $type, $y]) {
            $schema['fields'][] = [
                'id' => $id,
                'recipient_id' => 'signer',
                'type' => $type,
                'page' => 1,
                'rect' => ['x' => 60, 'y' => $y, 'width' => $type === 'checkbox' ? 12 : 120, 'height' => 12],
                'required' => false,
                'read_only' => false,
            ];
        }

        return $schema;
    }

    /** The one `contracts.envelope_terms_not_applied` event about this instrument, or null. */
    private function notApplied(ContractInstrument $instrument): ?AuditEvent
    {
        $events = AuditEvent::query()
            ->where('action', ContractRecorder::TERMS_NOT_APPLIED)
            ->get()
            ->filter(static fn (AuditEvent $event): bool => ($event->payload['instrument'] ?? null) === $instrument->public_id);

        $this->assertLessThanOrEqual(1, $events->count());

        return $events->first();
    }

    private function record(Envelope $envelope): ContractInstrument
    {
        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));
        $this->assertNotNull($instrument);

        return $instrument;
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function contractJson(Contract $contract): TestResponse
    {
        return $this->getJson('/api/v1/contracts/'.$contract->public_id, $this->headers())->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function historyEntry(Contract $contract, string $type): array
    {
        $entries = $this->getJson('/api/v1/contracts/'.$contract->public_id.'/history?limit=100', $this->headers())
            ->assertOk()
            ->json('data');

        foreach ($entries as $entry) {
            if ($entry['type'] === $type) {
                return $entry;
            }
        }

        $this->fail('No '.$type.' entry in the history.');
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return NativeApiScenario::headers($this->scenario->credential([Scope::ContractsRead]));
    }
}

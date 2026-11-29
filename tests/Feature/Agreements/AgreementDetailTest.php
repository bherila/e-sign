<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * One agreement on the sender's page: who may read it, who may act on it, and that its actions
 * are the native API's own transitions with the same refusals — audited against the person.
 */
final class AgreementDetailTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private User $sender;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
        $this->sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);
        $this->auditor = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor);
    }

    public function test_a_member_reads_the_agreement_and_an_outsider_or_another_tenant_finds_nothing(): void
    {
        $envelope = $this->scenario->signing->sent(['title' => 'Synthetic detail NDA']);

        $this->actingAs($this->auditor)->get($this->url($envelope))->assertOk()->assertSee('id="agreement"', false);

        $this->actingAs($this->auditor)
            ->getJson($this->url($envelope))
            ->assertOk()
            ->assertJsonPath('envelope.id', $envelope->public_id)
            ->assertJsonPath('envelope.title', 'Synthetic detail NDA')
            ->assertJsonPath('permissions.manage', false)
            ->assertJsonPath('actions.send', false)
            ->assertJsonPath('actions.cancel', false)
            ->assertJsonCount(1, 'documents');

        $this->actingAs(User::factory()->create())->get($this->url($envelope))->assertNotFound();

        // An envelope of another workspace, addressed through this one, does not exist.
        $other = NativeApiScenario::create()->signing->draft();
        $this->actingAs($this->sender)
            ->get('/workspaces/'.$this->scenario->workspace->public_id.'/agreements/'.$other->public_id)
            ->assertNotFound();
    }

    public function test_a_sender_sends_a_prepared_draft_and_the_action_is_audited_against_them(): void
    {
        $envelope = $this->scenario->signing->preparedDraft();

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope))
            ->assertJsonPath('actions.send', true)
            ->assertJsonPath('actions.cancel', true);

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, '/send'))
            ->assertOk()
            ->assertJsonPath('envelope.state', 'sent')
            ->assertJsonPath('actions.send', false);

        $this->assertSame(EnvelopeState::Sent, $envelope->refresh()->state);
        $this->assertDatabaseHas('esign_audit_events', [
            'action' => 'agreements.envelope_sent',
            'actor_type' => 'user',
            'actor_id' => (string) $this->sender->getKey(),
        ]);
    }

    public function test_sending_an_unprepared_draft_lists_every_problem(): void
    {
        $envelope = $this->scenario->signing->draft();

        $response = $this->actingAs($this->sender)
            ->postJson($this->url($envelope, '/send'))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'send_preconditions_failed');

        $this->assertNotEmpty($response->json('error.details.problems'));
        $this->assertSame(EnvelopeState::Draft, $envelope->refresh()->state);
    }

    public function test_a_role_without_create_envelopes_cannot_send_or_cancel(): void
    {
        $envelope = $this->scenario->signing->preparedDraft();

        $this->actingAs($this->auditor)->postJson($this->url($envelope, '/send'))->assertForbidden();
        $this->actingAs($this->auditor)->postJson($this->url($envelope, '/cancel'))->assertForbidden();
        $this->assertSame(EnvelopeState::Draft, $envelope->refresh()->state);
    }

    public function test_cancelling_records_the_optional_reason_and_a_closed_agreement_cannot_be_cancelled_again(): void
    {
        $envelope = $this->scenario->signing->sent();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, '/cancel'), ['reason' => 'Superseded by a newer synthetic draft'])
            ->assertOk()
            ->assertJsonPath('envelope.state', 'cancelled')
            ->assertJsonPath('envelope.cancel_reason', 'Superseded by a newer synthetic draft')
            ->assertJsonPath('actions.cancel', false);

        $this->assertDatabaseHas('esign_audit_events', ['action' => 'agreements.envelope_cancelled']);

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, '/cancel'))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_transition');
    }

    public function test_a_reason_longer_than_the_state_machine_keeps_is_refused(): void
    {
        $envelope = $this->scenario->signing->sent();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, '/cancel'), ['reason' => str_repeat('x', 501)])
            ->assertUnprocessable();

        $this->assertSame(EnvelopeState::Sent, $envelope->refresh()->state);
    }

    public function test_the_timeline_lists_the_envelopes_events(): void
    {
        $envelope = $this->scenario->signing->sent();

        $this->actingAs($this->auditor)
            ->getJson($this->url($envelope, '/events'))
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['next_cursor']]);
    }

    public function test_artifacts_are_refused_until_the_agreement_completes(): void
    {
        $envelope = $this->scenario->signing->sent();

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope, '/artifacts/anything/download'))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'not_completed');

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope, '/evidence-bundle'))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'not_completed');
    }

    private function url(Envelope $envelope, string $suffix = ''): string
    {
        return '/workspaces/'.$this->scenario->workspace->public_id.'/agreements/'.$envelope->public_id.$suffix;
    }
}

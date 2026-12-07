<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\SendRequests;

use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Agents\AgentPermissions;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Integration\SendRequests\SendRequest;
use App\Domain\Integration\SendRequests\SendRequests;
use App\Domain\Integration\SendRequests\SendRequestState;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Agent send requests (issue #252): an agent that may not send asks to, over REST or MCP; the
 * person it acts for and the workspace's owners and administrators are told, see it on the
 * agreement and in the list, and approve it (the envelope is sent once, as the approver, exactly
 * as the draft stood) or decline it with a reason the agent reads. An edit, the clock, or a send
 * by someone else settles it otherwise, and every settlement is one compare-and-swap that exactly
 * one contender wins.
 */
final class SendRequestTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    private const REST_SCOPE = 'envelopes:read envelopes:write templates:read';

    private const MCP_SCOPE = 'mcp:use envelopes:read envelopes:write templates:read';

    private NativeApiScenario $scenario;

    private User $owner;

    private User $sender;

    private User $otherSender;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
        $this->owner = User::factory()->create(['name' => 'Example Owner', 'email' => 'owner@example.test']);
        $this->member($this->scenario->workspace, $this->owner, WorkspaceRole::Owner);
        $this->sender = User::factory()->create(['name' => 'Example Sender', 'email' => 'sender@example.test']);
        $this->member($this->scenario->workspace, $this->sender, WorkspaceRole::Sender);
        $this->otherSender = User::factory()->create(['name' => 'Other Sender', 'email' => 'other@example.test']);
        $this->member($this->scenario->workspace, $this->otherSender, WorkspaceRole::Sender);
        $this->auditor = User::factory()->create(['name' => 'Example Auditor', 'email' => 'auditor@example.test']);
        $this->member($this->scenario->workspace, $this->auditor, WorkspaceRole::Auditor);
    }

    // ------------------------------------------------------------------ asking

    public function test_a_rest_send_by_an_agent_that_may_not_send_records_a_request_and_answers_202(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);

        $response = $this->agentPost('/api/v1/envelopes/'.$draft.'/send', $headers + ['Idempotency-Key' => 'ask-1'])
            ->assertStatus(202)
            ->assertJsonPath('approval', 'pending')
            ->assertJsonPath('id', $draft)
            ->assertJsonPath('state', 'draft')
            ->assertJsonPath('send_request.state', 'pending')
            ->assertJsonPath('send_request.requested_via', 'rest')
            ->assertJsonPath('send_request.requested_by.type', 'person')
            ->assertJsonPath('send_request.requested_by.name', 'Example Sender')
            ->assertJsonPath('send_request.requested_by.client_name', 'Synthetic agent')
            ->assertJsonPath('send_request.expires_at', '2026-06-22T12:00:00+00:00')
            ->assertJsonPath('send_request.decline_reason', null);

        $this->assertStringContainsString('/agreements/'.$draft, (string) $response->json('console_url'));

        $request = SendRequest::query()->sole();
        $this->assertSame(SendRequestState::Pending, $request->state);
        $this->assertSame($this->sender->getKey(), $request->requested_by_user_id);
        $this->assertSame('Synthetic agent', $request->oauth_client_name);
        $this->assertNotNull($request->oauth_client_id);
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);

        // The same key replays the stored 202; a repeat without a key returns the request already
        // pending. Neither asks twice, mails twice or audits twice.
        $this->agentPost('/api/v1/envelopes/'.$draft.'/send', $headers + ['Idempotency-Key' => 'ask-1'])
            ->assertStatus(202)
            ->assertJsonPath('send_request.id', $request->public_id)
            ->assertHeader('Idempotency-Replayed', 'true');
        $this->agentPost('/api/v1/envelopes/'.$draft.'/send', $headers)
            ->assertStatus(202)
            ->assertJsonPath('approval', 'pending')
            ->assertJsonPath('send_request.id', $request->public_id);

        $this->assertSame(1, SendRequest::query()->count());

        // Told: the person the agent acts for and the owner, by email, once each.
        $mail = OutboundMail::query()->where('kind', MailKind::SendRequest->value)->orderBy('to_email')->get();
        $this->assertSame(['owner@example.test', 'sender@example.test'], $mail->pluck('to_email')->all());
        $this->assertSame('Example Sender\'s agent (Synthetic agent) asked to send "'.$this->envelope($draft)->title.'"', $mail->first()?->subject);

        $event = AuditEvent::query()->where('action', SendRequests::ACTION_REQUESTED)->sole();
        $this->assertSame('user', $event->actor_type);
        $this->assertSame((string) $this->sender->getKey(), $event->actor_id);
        $this->assertSame($request->public_id, $event->payload['send_request']);
        $this->assertSame($request->content_sha256, $event->payload['content_sha256']);
        $this->assertSame(2, $event->payload['notified']);

        // Nothing was sent.
        $this->assertSame(0, $this->sends($draft));
    }

    public function test_send_envelope_over_mcp_asks_and_get_envelope_reads_the_request(): void
    {
        $draft = $this->draft($this->restAgent());
        $authorization = 'Bearer '.$this->connectAgent($this->sender, $this->scenario->workspace, self::MCP_SCOPE)['access_token'];
        $this->asNobody();
        $whoami = $this->mcpCall($authorization, 'whoami')['structuredContent'];
        $this->assertFalse($whoami['agents_may_send']);
        $this->assertTrue($whoami['agents_may_request_send']);

        $this->asNobody();
        $result = $this->mcpCall($authorization, 'send_envelope', ['envelope' => $draft, 'idempotency_key' => 'mcp-ask']);
        $this->assertFalse($result['isError'] ?? false, json_encode($result) ?: '');
        $this->assertSame('pending', $result['structuredContent']['approval']);
        $this->assertSame('draft', $result['structuredContent']['state']);
        $this->assertSame('pending', $result['structuredContent']['send_request']['state']);
        $this->assertSame('mcp', $result['structuredContent']['send_request']['requested_via']);

        $this->asNobody();
        $read = $this->mcpCall($authorization, 'get_envelope', ['envelope' => $draft])['structuredContent'];
        $this->assertSame('pending', $read['send_request']['state']);
        $this->assertSame(SendRequest::VIA_MCP, SendRequest::query()->sole()->requested_via);
        $event = AuditEvent::query()->where('action', SendRequests::ACTION_REQUESTED)->sole();
        $this->assertSame('mcp', $event->payload['via'] ?? null);
        $this->assertSame('mcp', $event->payload['requested_via']);
    }

    public function test_a_service_credential_asks_over_mcp_while_its_flag_is_off_and_sends_over_rest(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::EnvelopesWrite, Scope::TemplatesRead]);
        $draft = $this->draft(NativeApiScenario::headers($credential));

        $result = $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft, 'idempotency_key' => 'svc-ask']);
        $this->assertSame('pending', $result['structuredContent']['approval']);
        $this->assertSame('service_credential', $result['structuredContent']['send_request']['requested_by']['type']);
        $this->assertSame($credential->credential->label, $result['structuredContent']['send_request']['requested_by']['name']);

        $request = SendRequest::query()->sole();
        $this->assertNull($request->requested_by_user_id);
        $this->assertSame($credential->credential->getKey(), $request->service_credential_id);
        $this->assertSame('system', AuditEvent::query()->where('action', SendRequests::ACTION_REQUESTED)->sole()->actor_type);

        // Only the owners and administrators are told: no person asked.
        $this->assertSame(['owner@example.test'], OutboundMail::query()->where('kind', MailKind::SendRequest->value)->pluck('to_email')->all());

        // Over REST the credential is an integration and sends as its scopes allow; that send
        // also settles the request it made over MCP.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/envelopes/'.$draft.'/send', [], NativeApiScenario::headers($credential, ['Idempotency-Key' => 'svc-send']))
            ->assertOk()
            ->assertJsonPath('state', 'sent')
            ->assertJsonPath('send_request.state', 'invalidated')
            ->assertJsonPath('send_request.invalidated_reason', 'envelope_sent');
    }

    public function test_an_agent_that_may_send_sends_and_no_request_is_made(): void
    {
        $this->setCeilings($this->sender, send: true);
        $headers = $this->restAgent();
        $draft = $this->draft($headers);

        $this->agentPost('/api/v1/envelopes/'.$draft.'/send', $headers + ['Idempotency-Key' => 'direct'])
            ->assertOk()
            ->assertJsonPath('state', 'sent')
            ->assertJsonPath('send_request', null)
            ->assertJsonMissingPath('approval');

        $this->assertSame(0, SendRequest::query()->count());
    }

    public function test_asking_to_send_an_envelope_that_is_not_a_draft_is_the_ordinary_conflict(): void
    {
        $headers = $this->restAgent();
        $sent = $this->scenario->signing->sent();

        $this->agentPost('/api/v1/envelopes/'.$sent->public_id.'/send', $headers + ['Idempotency-Key' => 'not-draft'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_transition');

        $this->assertSame(0, SendRequest::query()->count());
    }

    // ------------------------------------------------------------------ approving

    public function test_approving_sends_once_as_the_approver_and_the_agent_reads_approved(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();

        $panel = $this->panel($this->owner, $draft);
        $this->assertSame('pending', $panel['state']);
        $this->assertTrue($panel['canApprove']);
        $this->assertSame("Example Sender's agent (Synthetic agent)", $panel['requestedBy']);
        $this->assertSame($request->content_sha256, $panel['digest']['sha256']);
        $this->assertSame($this->envelope($draft)->documentSet()->entries[0]->pageCount, $panel['digest']['documents'][0]['pageCount']);
        $this->assertNotEmpty($panel['digest']['documents'][0]['viewUrl']);
        $this->assertSame(['buyer', 'seller'], array_column($panel['digest']['recipients'], 'schema_recipient_id'));
        $this->assertNotEmpty($panel['digest']['invitations'][0]['subject']);
        $this->assertNotEmpty(array_merge(...array_column($panel['digest']['recipients'], 'fields')));
        $this->assertFalse($this->page($this->owner, $draft)->json('actions.send'));

        $this->approve($this->owner, $draft, $request, $panel['digest']['sha256'])
            ->assertOk()
            ->assertJsonPath('envelope.state', 'sent')
            ->assertJsonPath('sendRequest.state', 'approved')
            ->assertJsonPath('sendRequest.settledBy', 'Example Owner');

        $this->assertSame(EnvelopeState::Sent, $this->envelope($draft)->state);
        $request->refresh();
        $this->assertSame(SendRequestState::Approved, $request->state);
        $this->assertSame($this->owner->getKey(), $request->settled_by_user_id);
        $this->assertNull($request->pending_envelope_id);
        $this->assertSame(1, $this->sends($draft));

        foreach ([SendRequests::ACTION_APPROVED, 'agreements.envelope_sent'] as $action) {
            $event = AuditEvent::query()->where('action', $action)->sole();
            $this->assertSame('user', $event->actor_type);
            $this->assertSame((string) $this->owner->getKey(), $event->actor_id);
        }

        // A second approval, by anyone, sends nothing more.
        $this->approve($this->sender, $draft, $request, $panel['digest']['sha256'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.details.reason', 'not_pending')
            ->assertJsonPath('error.details.state', 'approved');
        $this->assertSame(1, $this->sends($draft));
        $this->assertSame(1, AuditEvent::query()->where('action', SendRequests::ACTION_APPROVED)->count());

        $this->agentGet('/api/v1/envelopes/'.$draft, $headers)
            ->assertOk()
            ->assertJsonPath('state', 'sent')
            ->assertJsonPath('send_request.state', 'approved')
            ->assertJsonPath('send_request.settled_by', 'Example Owner');
    }

    public function test_the_person_the_agent_acts_for_may_approve_their_own_agents_request(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);

        $panel = $this->panel($this->sender, $draft);
        $this->approve($this->sender, $draft, SendRequest::query()->sole(), $panel['digest']['sha256'])->assertOk();

        $this->assertSame(EnvelopeState::Sent, $this->envelope($draft)->state);
    }

    public function test_only_the_person_asked_for_and_owners_or_administrators_see_or_decide_a_request(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $digest = $request->content_sha256;

        // Another sender and an auditor do not see it, on the agreement or in the list.
        $this->assertNull($this->page($this->otherSender, $draft)->json('sendRequest'));
        $this->assertNull($this->page($this->auditor, $draft)->json('sendRequest'));
        $this->assertSame([], $this->listPage($this->otherSender)['approvals']);
        $this->assertSame([], $this->listPage($this->auditor)['approvals']);
        // Nor nested in the agreement's envelope, which the page also carries.
        $this->assertNull($this->page($this->otherSender, $draft)->json('envelope.send_request'));
        $this->assertNull($this->page($this->auditor, $draft)->json('envelope.send_request'));
        $this->assertSame('pending', $this->page($this->owner, $draft)->json('envelope.send_request.state'));

        foreach ([$this->otherSender, $this->auditor] as $person) {
            $this->approve($person, $draft, $request, $digest)->assertForbidden();
            $this->decline($person, $draft, $request, 'No')->assertForbidden();
        }

        $this->actingAs(User::factory()->create())
            ->postJson($this->decisionUrl($draft, $request, 'approve'), ['digest' => $digest])
            ->assertNotFound();

        // An administrator sees it and may approve it.
        $admin = User::factory()->create(['name' => 'Example Admin']);
        $this->member($this->scenario->workspace, $admin, WorkspaceRole::Admin);
        $this->assertTrue($this->panel($admin, $draft)['canApprove']);

        $this->assertSame(SendRequestState::Pending, $request->refresh()->state);
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);

        // The owner and the person asked for see it in the list.
        $this->assertSame([$draft], array_column($this->listPage($this->owner)['approvals'], 'envelopeId'));
        $this->assertSame([$draft], array_column($this->listPage($this->sender)['approvals'], 'envelopeId'));
    }

    public function test_an_approval_needs_the_digest_it_was_shown(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();

        $this->actingAs($this->owner)
            ->postJson($this->decisionUrl($draft, $request, 'approve'), [])
            ->assertUnprocessable();
    }

    // ------------------------------------------------------------------ declining

    public function test_declining_records_the_reason_and_the_agent_reads_it(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();

        $this->decline($this->owner, $draft, $request, '  Wait for the revised price schedule.  ')
            ->assertOk()
            ->assertJsonPath('envelope.state', 'draft')
            ->assertJsonPath('sendRequest.state', 'declined')
            ->assertJsonPath('sendRequest.declineReason', 'Wait for the revised price schedule.');

        $this->agentGet('/api/v1/envelopes/'.$draft, $headers)
            ->assertJsonPath('state', 'draft')
            ->assertJsonPath('send_request.state', 'declined')
            ->assertJsonPath('send_request.decline_reason', 'Wait for the revised price schedule.')
            ->assertJsonPath('send_request.settled_by', 'Example Owner');

        $event = AuditEvent::query()->where('action', SendRequests::ACTION_DECLINED)->sole();
        $this->assertSame((string) $this->owner->getKey(), $event->actor_id);
        $this->assertSame('Wait for the revised price schedule.', $event->payload['reason']);

        // Settled: neither a second decline nor an approval moves it.
        $this->decline($this->sender, $draft, $request, null)->assertStatus(409)->assertJsonPath('error.details.state', 'declined');
        $this->approve($this->owner, $draft, $request, $request->content_sha256)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_pending');
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);

        // The agent may ask again: a new request.
        $this->ask($headers, $draft, 'ask-again');
        $this->assertSame(2, SendRequest::query()->count());
        $this->assertSame(1, SendRequest::query()->where('state', SendRequestState::Pending->value)->count());
    }

    public function test_a_decline_reason_longer_than_kept_is_refused(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);

        $this->decline($this->owner, $draft, SendRequest::query()->sole(), str_repeat('x', 501))->assertUnprocessable();
        $this->assertSame(SendRequestState::Pending, SendRequest::query()->sole()->state);
    }

    // ------------------------------------------------------------------ what was approved is what was asked

    public function test_an_edit_to_the_draft_invalidates_the_request(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $digest = $this->panel($this->owner, $draft)['digest']['sha256'];

        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/envelopes/'.$draft, ['title' => 'Synthetic renamed NDA'], $headers)->assertOk();

        $request->refresh();
        $this->assertSame(SendRequestState::Invalidated, $request->state);
        $this->assertSame(SendRequest::INVALIDATED_DRAFT_CHANGED, $request->invalidated_reason);
        $event = AuditEvent::query()->where('action', SendRequests::ACTION_INVALIDATED)->sole();
        $this->assertSame('draft_changed', $event->payload['reason']);

        $this->agentGet('/api/v1/envelopes/'.$draft, $headers)
            ->assertJsonPath('send_request.state', 'invalidated')
            ->assertJsonPath('send_request.invalidated_reason', 'draft_changed');

        // The page the approver had open is out of date: refused, nothing sent.
        $this->approve($this->owner, $draft, $request, $digest)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'stale_digest')
            ->assertJsonPath('error.details.state', 'invalidated');
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);
        $this->assertSame([], $this->listPage($this->owner)['approvals']);
    }

    public function test_a_changed_draft_is_stale_even_where_nothing_has_settled_the_request_yet(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $digest = $this->panel($this->owner, $draft)['digest']['sha256'];

        // A change by a path that does not settle requests: the request is still pending as stored.
        Envelope::query()->where('public_id', $draft)->update(['title' => 'Synthetic changed underneath']);
        $this->assertSame(SendRequestState::Pending, $request->refresh()->state);

        // Its readers already see it as invalidated, without anything having been written.
        $this->agentGet('/api/v1/envelopes/'.$draft, $headers)->assertJsonPath('send_request.state', 'invalidated');
        $this->assertSame(SendRequestState::Pending, $request->refresh()->state);

        $this->approve($this->owner, $draft, $request, $digest)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'stale_digest');
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);
        $this->assertSame(SendRequestState::Invalidated, $request->refresh()->state);
    }

    public function test_a_change_to_an_inherited_setting_makes_the_request_stale(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $panel = $this->panel($this->owner, $draft);
        $digest = $panel['digest']['sha256'];

        // The draft holds no value of its own: it meets the workspace's.
        $this->assertNull($this->envelope($draft)->require_otp);
        $requireOtp = (bool) $panel['digest']['settings']['require_otp'];

        Workspace::query()->whereKey($this->scenario->workspace->getKey())->update(['require_otp' => ! $requireOtp]);

        // What a recipient would meet changed, so what approving sends is no longer what was shown.
        $this->agentGet('/api/v1/envelopes/'.$draft, $headers)->assertJsonPath('send_request.state', 'invalidated');
        $this->approve($this->owner, $draft, $request, $digest)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'stale_digest');
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);
    }

    public function test_a_digest_the_draft_does_not_match_is_refused_and_the_request_stays_pending(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();

        $this->approve($this->owner, $draft, $request, str_repeat('0', 64))
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'stale_digest')
            ->assertJsonPath('error.details.state', 'pending');
        $this->assertSame(SendRequestState::Pending, $request->refresh()->state);
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);

        // The page as it is now approves.
        $this->approve($this->owner, $draft, $request, $this->panel($this->owner, $draft)['digest']['sha256'])->assertOk();
        $this->assertSame(EnvelopeState::Sent, $this->envelope($draft)->state);
    }

    public function test_a_person_sending_or_discarding_the_draft_settles_the_request(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);

        // The console's own Send is offered to someone who may send, for a draft not waiting on them.
        $this->actingAs($this->otherSender)->postJson($this->agreementUrl($draft, '/send'))->assertOk();

        $request = SendRequest::query()->sole();
        $this->assertSame(SendRequestState::Invalidated, $request->state);
        $this->assertSame(SendRequest::INVALIDATED_ENVELOPE_SENT, $request->invalidated_reason);

        $second = $this->draft($headers);
        $this->ask($headers, $second, 'ask-second');
        $this->actingAs($this->owner)->postJson($this->agreementUrl($second, '/cancel'))->assertOk();
        $this->assertSame(
            SendRequest::INVALIDATED_ENVELOPE_CLOSED,
            SendRequest::query()->where('envelope_id', $this->envelope($second)->getKey())->sole()->invalidated_reason,
        );
    }

    // ------------------------------------------------------------------ expiry

    public function test_a_request_expires_after_its_time_lazily_on_read_and_for_good_on_the_next_action(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $digest = $request->content_sha256;

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->agentGet('/api/v1/envelopes/'.$draft, $headers)->assertJsonPath('send_request.state', 'expired');
        $this->assertSame(SendRequestState::Pending, $request->refresh()->state, 'A read writes nothing.');
        $this->assertSame([], $this->listPage($this->owner)['approvals']);

        $this->approve($this->owner, $draft, $request, $digest)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_pending')
            ->assertJsonPath('error.details.state', 'expired');

        $this->assertSame(SendRequestState::Expired, $request->refresh()->state);
        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);
        $event = AuditEvent::query()->where('action', SendRequests::ACTION_EXPIRED)->sole();
        $this->assertSame((string) $this->owner->getKey(), $event->actor_id);
    }

    public function test_the_scheduled_sweep_settles_lapsed_and_changed_requests_and_the_lifetime_is_configurable(): void
    {
        config(['esign.agents.send_request_ttl_hours' => 24]);
        $headers = $this->restAgent();
        $lapsing = $this->draft($headers);
        $this->ask($headers, $lapsing, 'lapsing');
        $changing = $this->draft($headers);
        $this->ask($headers, $changing, 'changing');
        $standing = SendRequest::query()->where('envelope_id', $this->envelope($lapsing)->getKey())->sole();
        $this->assertSame('2026-06-16T12:00:00+00:00', $standing->expires_at->toIso8601String());

        Envelope::query()->where('public_id', $changing)->update(['title' => 'Synthetic changed underneath']);

        $this->travel(23)->hours();
        $this->artisan('esign:agents:settle-send-requests')->assertSuccessful();
        $this->assertSame(SendRequestState::Pending, $standing->refresh()->state);
        $this->assertSame(1, SendRequest::query()->where('state', SendRequestState::Invalidated->value)->count());

        $this->travel(2)->hours();
        $this->artisan('esign:agents:settle-send-requests')->assertSuccessful();
        $this->assertSame(SendRequestState::Expired, $standing->refresh()->state);
        $this->assertSame('system', AuditEvent::query()->where('action', SendRequests::ACTION_EXPIRED)->sole()->actor_type);
        $this->assertSame(1, AuditEvent::query()->where('action', SendRequests::ACTION_INVALIDATED)->count());

        // Running it again finds nothing left to do.
        $this->assertSame(['expired' => 0, 'invalidated' => 0], app(SendRequests::class)->sweep());
    }

    // ------------------------------------------------------------------ settled once

    public function test_a_settlement_that_lands_between_the_read_and_the_swap_wins_and_the_approval_sends_nothing(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $digest = $this->panel($this->owner, $draft)['digest']['sha256'];

        // Right after the approval has read the request as pending, another decision commits.
        $this->onceAfter(
            static fn (QueryExecuted $query): bool => str_starts_with(self::plain($query), 'select * from envelope_send_requests where envelope_send_requests.id = ?'),
            static fn () => DB::table('envelope_send_requests')->where('id', $request->getKey())->update(['state' => 'declined', 'pending_envelope_id' => null]),
        );

        $this->approve($this->owner, $draft, $request, $digest)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_pending')
            ->assertJsonPath('error.details.state', 'declined');

        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);
        $this->assertSame(0, $this->sends($draft));
        $this->assertSame(0, AuditEvent::query()->where('action', SendRequests::ACTION_APPROVED)->count());
    }

    public function test_an_edit_that_lands_between_the_check_and_the_send_loses_nothing_and_sends_nothing(): void
    {
        $headers = $this->restAgent();
        $draft = $this->draft($headers);
        $this->ask($headers, $draft);
        $request = SendRequest::query()->sole();
        $digest = $this->panel($this->owner, $draft)['digest']['sha256'];

        // Right after the approval has swapped the request to approved, the draft moves on.
        $this->onceAfter(
            static fn (QueryExecuted $query): bool => str_starts_with(self::plain($query), 'update envelope_send_requests set'),
            static fn () => DB::table('envelopes')->where('public_id', $draft)->update(['version' => DB::raw('version + 1')]),
        );

        $this->approve($this->owner, $draft, $request, $digest)
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'stale_digest');

        $this->assertSame(EnvelopeState::Draft, $this->envelope($draft)->state);
        $this->assertNotSame(SendRequestState::Approved, $request->refresh()->state);
        $this->assertSame(0, $this->sends($draft));
        $this->assertSame(0, AuditEvent::query()->where('action', SendRequests::ACTION_APPROVED)->count());
    }

    public function test_approve_and_decline_in_either_order_settle_once(): void
    {
        $headers = $this->restAgent();
        $first = $this->draft($headers);
        $this->ask($headers, $first, 'first');
        $request = SendRequest::query()->sole();

        $this->approve($this->owner, $first, $request, $request->content_sha256)->assertOk();
        $this->decline($this->sender, $first, $request, 'Too late')
            ->assertStatus(409)
            ->assertJsonPath('error.details.state', 'approved');
        $this->assertNull($request->refresh()->decline_reason);

        $second = $this->draft($headers);
        $this->ask($headers, $second, 'second');
        $other = SendRequest::query()->where('envelope_id', $this->envelope($second)->getKey())->sole();

        $this->decline($this->sender, $second, $other, null)->assertOk();
        $this->approve($this->owner, $second, $other, $other->content_sha256)
            ->assertStatus(409)
            ->assertJsonPath('error.details.state', 'declined');
        $this->assertSame(EnvelopeState::Draft, $this->envelope($second)->state);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Run `$then` once, right after the first query `$when` matches has executed.
     *
     * @param  callable(QueryExecuted): bool  $when
     */
    private function onceAfter(callable $when, callable $then): void
    {
        $done = false;

        DB::listen(static function (QueryExecuted $query) use (&$done, $when, $then): void {
            if ($done || ! $when($query)) {
                return;
            }

            $done = true;
            $then();
        });
    }

    /** The query's SQL without identifier quoting, the same on every engine. */
    private static function plain(QueryExecuted $query): string
    {
        return strtolower(str_replace(['"', '`'], '', $query->sql));
    }

    /** @return array<string, string> */
    private function restAgent(?User $person = null): array
    {
        $tokens = $this->connectAgent($person ?? $this->sender, $this->scenario->workspace, self::REST_SCOPE, ['resource' => $this->restResource()]);

        return self::bearer($tokens['access_token']);
    }

    /** @param  array<string, string>  $headers */
    private function draft(array $headers): string
    {
        $id = (string) $this->agentPostJson('/api/v1/envelopes', [
            'template_version_id' => $this->scenario->publishedTemplateVersion()->public_id,
            'values' => ['agreement_effective_date' => '2026-07-01'],
        ], $headers)->assertCreated()->json('id');

        return $id;
    }

    /** @param  array<string, string>  $headers */
    private function ask(array $headers, string $draft, string $key = 'ask'): void
    {
        $this->agentPost('/api/v1/envelopes/'.$draft.'/send', $headers + ['Idempotency-Key' => $key])
            ->assertStatus(202)
            ->assertJsonPath('approval', 'pending');
    }

    /** @param  array<string, string>  $headers */
    private function agentPost(string $url, array $headers): TestResponse
    {
        return $this->agentPostJson($url, [], $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function agentPostJson(string $url, array $body, array $headers): TestResponse
    {
        $this->asNobody();

        return $this->postJson($url, $body, $headers);
    }

    /** @param  array<string, string>  $headers */
    private function agentGet(string $url, array $headers): TestResponse
    {
        $this->asNobody();

        return $this->getJson($url, $headers);
    }

    private function asNobody(): void
    {
        $this->app['auth']->forgetGuards();

        if (auth()->check()) {
            auth()->logout();
        }

        $this->app['auth']->forgetGuards();
    }

    private function page(User $person, string $draft): TestResponse
    {
        $this->asNobody();

        return $this->actingAs($person)->getJson($this->agreementUrl($draft))->assertOk();
    }

    /** @return array<string, mixed> */
    private function panel(User $person, string $draft): array
    {
        $panel = $this->page($person, $draft)->json('sendRequest');
        $this->assertIsArray($panel);

        return $panel;
    }

    /** @return array<string, mixed> */
    private function listPage(User $person): array
    {
        $this->asNobody();
        $page = $this->actingAs($person)->get('/workspaces/'.$this->scenario->workspace->public_id.'/agreements')->assertOk()->viewData('page');
        $this->assertIsArray($page);

        return $page;
    }

    private function approve(User $person, string $draft, SendRequest $request, string $digest): TestResponse
    {
        $this->asNobody();

        return $this->actingAs($person)->postJson($this->decisionUrl($draft, $request, 'approve'), ['digest' => $digest]);
    }

    private function decline(User $person, string $draft, SendRequest $request, ?string $reason): TestResponse
    {
        $this->asNobody();

        return $this->actingAs($person)->postJson($this->decisionUrl($draft, $request, 'decline'), ['reason' => $reason]);
    }

    private function decisionUrl(string $draft, SendRequest $request, string $decision): string
    {
        return $this->agreementUrl($draft, '/send-requests/'.$request->public_id.'/'.$decision);
    }

    private function agreementUrl(string $draft, string $suffix = ''): string
    {
        return '/workspaces/'.$this->scenario->workspace->public_id.'/agreements/'.$draft.$suffix;
    }

    /** How many times the envelope was sent: the state machine's `sent` events for it. */
    private function sends(string $id): int
    {
        return count(array_filter(
            $this->scenario->signing->sink->recorded,
            static fn (array $entry): bool => $entry['envelope'] === $id && $entry['event'] === EnvelopeEvent::Sent,
        ));
    }

    private function envelope(string $id): Envelope
    {
        return Envelope::query()->where('public_id', $id)->sole();
    }

    private function setCeilings(User $person, ?bool $send = null): void
    {
        $workspace = $this->scenario->workspace;
        $membership = WorkspaceMembership::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $person->getKey())
            ->sole();

        app(AgentPermissions::class)->setCeilings(Workspace::query()->findOrFail($workspace->getKey()), $this->owner, $membership, null, $send);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Preparation\Templates\Models\TemplateVersion;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * The sender's new-agreement flow and draft corrections. Creation is EnvelopeService's, as for
 * the native API, with the signed-in person as creator; what is pinned here is what the page
 * adds: copies, create-and-send that keeps the draft when the gate refuses, the one-off
 * template's retirement, and who may do any of it.
 */
final class ComposeAgreementTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private User $sender;

    private TemplateVersion $version;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
        $this->sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);
        $this->version = $this->scenario->publishedTemplateVersion();
    }

    public function test_the_page_is_for_roles_that_create_envelopes(): void
    {
        $auditor = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor);

        $this->actingAs($this->sender)->get($this->url('/new'))->assertOk()->assertSee('id="compose-agreement"', false);
        $this->actingAs($auditor)->get($this->url('/new'))->assertForbidden();
        $this->actingAs($auditor)->postJson($this->url(), $this->body())->assertForbidden();
    }

    public function test_a_draft_is_created_from_a_template_with_contacts_copies_and_the_person_as_creator(): void
    {
        $response = $this->actingAs($this->sender)
            ->postJson($this->url(), $this->body([
                'copies' => [['name' => 'Synthetic Legal', 'email' => 'legal@example.test']],
            ]))
            ->assertCreated()
            ->assertJsonPath('envelope.state', 'draft');

        $envelope = Envelope::query()->where('public_id', $response->json('envelope.id'))->firstOrFail();

        $this->assertSame($this->sender->getKey(), $envelope->created_by);
        $this->assertSame('Synthetic NDA for Dana', $envelope->title);
        $this->assertSame('dana@buyer.example.test', $this->recipient($envelope, 'buyer')->email);
        $this->assertTrue($envelope->recipients()->where('email', 'legal@example.test')->exists());
        $this->assertDatabaseHas('esign_audit_events', [
            'action' => 'integration.native.envelope_created',
            'actor_type' => 'user',
            'actor_id' => (string) $this->sender->getKey(),
        ]);
        $response->assertJsonPath('url', url($this->url('/'.$envelope->public_id)));
    }

    public function test_create_and_send_sends_a_ready_agreement(): void
    {
        $this->actingAs($this->sender)
            ->postJson($this->url(), $this->body(['values' => $this->prefills(), 'send' => true]))
            ->assertCreated()
            ->assertJsonPath('envelope.state', 'sent');
    }

    public function test_a_refused_send_keeps_the_draft_and_lists_every_problem(): void
    {
        $response = $this->actingAs($this->sender)
            ->postJson($this->url(), $this->body(['send' => true]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'send_preconditions_failed');

        $this->assertNotEmpty($response->json('error.details.problems'));
        $this->assertIsString($response->json('error.details.draft_url'));
        $this->assertSame(EnvelopeState::Draft, Envelope::query()->sole()->state);
    }

    public function test_a_placeholder_address_left_from_the_template_cannot_be_sent(): void
    {
        $body = $this->body(['values' => $this->prefills(), 'send' => true]);
        $body['recipients'][1]['email'] = 'seller@placeholder.invalid';

        $response = $this->actingAs($this->sender)->postJson($this->url(), $body)->assertUnprocessable();

        $this->assertContains('recipient_missing_email', array_column((array) $response->json('error.details.problems'), 'code'));
    }

    public function test_a_one_off_template_is_retired_once_its_agreement_exists(): void
    {
        $this->actingAs($this->sender)
            ->postJson($this->url(), $this->body(['one_off' => true]))
            ->assertCreated();

        $this->assertNotNull($this->version->template->refresh()->retired_at);
    }

    public function test_a_draft_is_corrected_and_sent_and_a_sent_one_cannot_be_edited(): void
    {
        $created = $this->actingAs($this->sender)->postJson($this->url(), $this->body())->assertCreated();
        $id = (string) $created->json('envelope.id');

        $this->actingAs($this->sender)->get($this->url('/'.$id.'/edit'))->assertOk()->assertSee('id="compose-agreement"', false);

        $this->actingAs($this->sender)
            ->patchJson($this->url('/'.$id), [
                'recipients' => [['id' => 'seller', 'name' => 'Sam Corrected', 'email' => 'sam.corrected@seller.example.test']],
                'values' => $this->prefills(),
                'send' => true,
            ])
            ->assertOk()
            ->assertJsonPath('envelope.state', 'sent');

        $envelope = Envelope::query()->where('public_id', $id)->firstOrFail();
        $this->assertSame('sam.corrected@seller.example.test', $this->recipient($envelope, 'seller')->email);

        $this->actingAs($this->sender)->get($this->url('/'.$id.'/edit'))->assertRedirect($this->url('/'.$id));
        $this->actingAs($this->sender)
            ->patchJson($this->url('/'.$id), ['recipients' => [['id' => 'seller', 'name' => 'Too late']]])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_transition');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return array_replace([
            'template_version_id' => $this->version->public_id,
            'title' => 'Synthetic NDA for Dana',
            'expires_in_hours' => 72,
            'recipients' => [
                ['id' => 'buyer', 'name' => 'Dana Buyer', 'email' => 'dana@buyer.example.test'],
                ['id' => 'seller', 'name' => 'Sam Seller', 'email' => 'sam@seller.example.test'],
            ],
        ], $overrides);
    }

    /**
     * What the sender fills in for the shared two-signer fixture, computed the way the signing
     * suite computes it, from a throwaway draft of the same template.
     *
     * @return array<string, mixed>
     */
    private function prefills(): array
    {
        $probe = $this->scenario->signing->draft(['field_schema' => $this->version->field_schema]);

        return SigningFixtures::senderPrefills($probe);
    }

    private function recipient(Envelope $envelope, string $schemaId): EnvelopeRecipient
    {
        return $envelope->recipients()->where('schema_recipient_id', $schemaId)->firstOrFail();
    }

    private function url(string $suffix = ''): string
    {
        return '/workspaces/'.$this->scenario->workspace->public_id.'/agreements'.$suffix;
    }
}

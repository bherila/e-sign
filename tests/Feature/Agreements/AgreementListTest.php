<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Listing a workspace's envelopes, through the native API (`GET /api/v1/envelopes`) and the
 * sender's agreements page, which read the same catalog.
 *
 * Pinned: tenancy (another workspace's envelopes are never listed), newest first with a cursor
 * that neither skips nor repeats, a state filter that refuses an unknown state rather than
 * matching everything, and a search whose wildcards are literal.
 */
final class AgreementListTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
    }

    // ------------------------------------------------------------------ native API

    public function test_the_api_lists_this_workspaces_envelopes_newest_first_and_no_others(): void
    {
        $first = $this->scenario->signing->draft(['title' => 'First synthetic NDA']);
        $second = $this->scenario->signing->sent(['title' => 'Second synthetic NDA']);

        $other = NativeApiScenario::create();
        $other->signing->draft(['title' => 'Another tenant']);

        $this->getJson('/api/v1/envelopes', NativeApiScenario::headers($this->scenario->credential()))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->public_id)
            ->assertJsonPath('data.0.state', 'sent')
            ->assertJsonPath('data.1.id', $first->public_id)
            ->assertJsonPath('data.0.recipients.0.schema_recipient_id', 'buyer')
            ->assertJsonPath('meta.next_cursor', null);
    }

    public function test_the_cursor_walks_newest_first_without_skipping_or_repeating(): void
    {
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $this->scenario->signing->draft(['title' => "Synthetic NDA {$n}"])->public_id;
        }

        $headers = NativeApiScenario::headers($this->scenario->credential());
        $seen = [];
        $cursor = null;

        do {
            $response = $this->getJson('/api/v1/envelopes?limit=2'.($cursor ? '&cursor='.$cursor : ''), $headers)->assertOk();
            $seen = [...$seen, ...array_column((array) $response->json('data'), 'id')];
            $cursor = $response->json('meta.next_cursor');
        } while (is_string($cursor));

        $this->assertSame(array_reverse($ids), $seen);
    }

    public function test_a_state_filter_narrows_and_an_unknown_state_is_refused(): void
    {
        $draft = $this->scenario->signing->draft();
        $this->scenario->signing->sent();
        $headers = NativeApiScenario::headers($this->scenario->credential());

        $this->getJson('/api/v1/envelopes?state=draft', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $draft->public_id);

        $this->getJson('/api/v1/envelopes?state=draft,sent', $headers)->assertOk()->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/envelopes?state=draft,signed', $headers)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_search_matches_title_or_party_and_wildcards_are_literal(): void
    {
        $byTitle = $this->scenario->signing->draft(['title' => 'Synthetic 100% NDA']);
        $this->scenario->signing->draft(['title' => 'Synthetic 1000 NDA']);
        $headers = NativeApiScenario::headers($this->scenario->credential());

        $this->getJson('/api/v1/envelopes?q='.urlencode('100%'), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $byTitle->public_id);

        $email = (string) $byTitle->recipients()->firstOrFail()->email;

        $this->getJson('/api/v1/envelopes?q='.urlencode($email), $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/envelopes?q=nothing-matches-this', $headers)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_listing_needs_the_read_scope(): void
    {
        $this->getJson('/api/v1/envelopes', NativeApiScenario::headers($this->scenario->credential([Scope::EnvelopesWrite])))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    // ------------------------------------------------------------------ the agreements page

    public function test_every_member_sees_the_page_and_an_outsider_finds_nothing(): void
    {
        $workspace = $this->scenario->workspace;
        $auditor = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Auditor);

        $this->actingAs($auditor)->get($this->pageUrl($workspace))->assertOk()->assertSee('id="agreements"', false);
        $this->actingAs(User::factory()->create())->get($this->pageUrl($workspace))->assertNotFound();
    }

    public function test_the_page_lists_the_same_rows_as_the_api(): void
    {
        $envelope = $this->scenario->signing->sent(['title' => 'Synthetic page NDA']);
        $sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);

        $this->actingAs($sender)
            ->getJson($this->pageUrl($this->scenario->workspace).'?state=sent')
            ->assertOk()
            ->assertJsonPath('data.0.id', $envelope->public_id)
            ->assertJsonPath('data.0.title', 'Synthetic page NDA');

        $this->actingAs($sender)
            ->getJson($this->pageUrl($this->scenario->workspace).'?state=nonsense')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_signing_in_lands_on_the_agreements_of_the_only_workspace(): void
    {
        $owner = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Owner);

        $this->actingAs($owner)->get('/dashboard')->assertRedirect($this->pageUrl($this->scenario->workspace));
        $this->actingAs($owner)->get('/dashboard?all=1')->assertOk()->assertSee('Your workspaces');
    }

    public function test_with_several_workspaces_the_list_is_shown_until_one_is_opened(): void
    {
        $owner = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Owner);
        $second = Workspace::factory()->create();
        $second->memberships()->create(['user_id' => $owner->getKey(), 'role' => WorkspaceRole::Sender->value]);

        $this->actingAs($owner)->get('/dashboard')->assertOk()->assertSee('Your workspaces');

        $this->actingAs($owner)->get($this->pageUrl($second))->assertOk();
        $this->actingAs($owner)->get('/dashboard')->assertRedirect($this->pageUrl($second));
    }

    private function pageUrl(Workspace $workspace): string
    {
        return '/workspaces/'.$workspace->public_id.'/agreements';
    }
}

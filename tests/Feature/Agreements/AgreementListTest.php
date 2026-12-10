<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Signing\Models\Envelope;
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

    public function test_date_ranges_are_half_open_and_combine(): void
    {
        $early = $this->scenario->signing->sent(['title' => 'Synthetic early NDA']);
        $late = $this->scenario->signing->sent(['title' => 'Synthetic late NDA']);
        $draft = $this->scenario->signing->draft(['title' => 'Synthetic draft NDA']);

        Envelope::query()->whereKey($early->getKey())->update([
            'created_at' => '2026-11-01 08:00:00',
            'completed_at' => '2026-11-10 12:00:00',
        ]);
        Envelope::query()->whereKey($late->getKey())->update([
            'created_at' => '2026-11-15 08:00:00',
            'completed_at' => '2026-11-20 00:00:00',
        ]);
        Envelope::query()->whereKey($draft->getKey())->update(['created_at' => '2026-11-20 00:00:00']);

        $headers = NativeApiScenario::headers($this->scenario->credential());
        $ids = fn (string $query): array => array_column(
            $this->getJson('/api/v1/envelopes?'.$query, $headers)->assertOk()->json('data'),
            'id',
        );

        $this->assertSame([$draft->public_id, $late->public_id], $ids('created_from=2026-11-15'));
        $this->assertSame([$early->public_id], $ids('created_before=2026-11-15'));

        // `_before` excludes its own instant and `_from` includes it, so consecutive ranges
        // split a boundary row exactly once.
        $this->assertSame([$early->public_id], $ids('completed_before=2026-11-20'));
        $this->assertSame([$late->public_id], $ids('completed_from=2026-11-20'));

        // An offset is honoured: 2026-11-19T19:00:00-05:00 is midnight UTC on the 20th.
        $this->assertSame([$late->public_id], $ids('completed_from='.urlencode('2026-11-19T19:00:00-05:00')));
        $this->assertSame([$early->public_id], $ids('completed_before='.urlencode('2026-11-19T19:00:00-05:00')));

        // A completion bound leaves out what has not completed.
        $this->assertSame([$late->public_id, $early->public_id], $ids('completed_from=2000-01-01'));

        $this->assertSame([$late->public_id], $ids('created_from=2026-11-02&completed_before=2026-12-01'));

        // A fractional bound is not truncated to the stored whole second: 00:00:00 is before
        // 00:00:00.500, so `_before` includes that row and `_from` leaves it out.
        $this->assertSame([$late->public_id, $early->public_id], $ids('completed_before='.urlencode('2026-11-20T00:00:00.500Z')));
        $this->assertSame([], $ids('completed_from='.urlencode('2026-11-20T00:00:00.500Z')));
        $this->assertSame([$draft->public_id, $late->public_id, $early->public_id], $ids('created_before='.urlencode('2026-11-20T00:00:00.000001Z')));
        $this->assertSame([], $ids('created_from='.urlencode('2026-11-20T00:00:00.000001Z')));
    }

    public function test_a_date_that_is_not_a_date_is_refused_by_name(): void
    {
        $headers = NativeApiScenario::headers($this->scenario->credential());

        foreach (['2026-02-31', '2026-11-20T25:00:00Z', '2026-11-20T09:30:00', 'yesterday', '20261120'] as $value) {
            $this->getJson('/api/v1/envelopes?created_from='.urlencode($value), $headers)
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'validation_failed')
                ->assertJsonStructure(['error' => ['details' => ['fields' => ['created_from']]]]);
        }

        $this->getJson('/api/v1/envelopes?completed_before='.str_repeat('9', 41), $headers)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_recipient_email_is_an_exact_case_insensitive_address(): void
    {
        $mine = $this->scenario->signing->draft(['title' => 'Synthetic addressed NDA']);
        $email = (string) $mine->recipients()->firstOrFail()->email;
        $headers = NativeApiScenario::headers($this->scenario->credential());

        $other = NativeApiScenario::create();
        $other->signing->draft(['title' => 'Another tenant, same address']);

        $this->getJson('/api/v1/envelopes?recipient_email='.urlencode(strtoupper($email)), $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->public_id);

        // Not a substring: `q` is for that.
        $this->getJson('/api/v1/envelopes?recipient_email='.urlencode(substr($email, 1)), $headers)
            ->assertOk()
            ->assertJsonCount(0, 'data');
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

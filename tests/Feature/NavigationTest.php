<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Http\View\AppNavigation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\DocumentWorkspace;
use Tests\TestCase;

/**
 * The signed-in chrome (App\Http\View\AppNavigation) and the public home page.
 *
 * The navigation is derived from membership rows, the same source the policy reads, so the
 * properties worth pinning are the ones that keep the chrome honest: it names the product, it
 * lists only the person's own workspaces, and it never offers a section their role cannot open.
 */
final class NavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_sees_what_the_service_is_and_where_to_sign_in(): void
    {
        config(['app.name' => 'Synthetic eSign']);

        $this->get('/')
            ->assertOk()
            ->assertSee('Synthetic eSign')
            ->assertSee(route('login'), false)
            ->assertDontSee('Scaffold only');
    }

    public function test_a_signed_in_person_is_sent_from_the_home_page_to_their_workspaces(): void
    {
        $this->actingAs(User::factory()->create())->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_the_navbar_names_the_product_and_only_the_persons_own_workspaces(): void
    {
        config(['app.name' => 'Synthetic eSign']);

        $mine = Workspace::factory()->create(['name' => 'Mine']);
        $theirs = Workspace::factory()->create(['name' => 'Theirs']);
        $owner = DocumentWorkspace::memberOf($mine, WorkspaceRole::Owner);
        DocumentWorkspace::memberOf($theirs, WorkspaceRole::Owner);

        $navigation = $this->navigation($this->actingAs($owner)->get('/dashboard?all=1'));

        $this->assertSame('Synthetic eSign', $navigation['productName']);
        $this->assertTrue($navigation['authenticated']);
        $this->assertSame(['Mine'], array_column($navigation['workspaces'], 'name'));
        // One workspace is the current one without anybody having to choose it.
        $this->assertSame($mine->public_id, $navigation['current']['publicId'] ?? null);
    }

    public function test_a_section_is_offered_only_to_a_role_that_can_open_it(): void
    {
        $workspace = Workspace::factory()->create();
        $owner = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Owner);
        $auditor = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Auditor);

        $ownerLinks = array_column($this->navigation($this->actingAs($owner)->get('/dashboard?all=1'))['current']['links'], 'label');
        $auditorLinks = array_column($this->navigation($this->actingAs($auditor)->get('/dashboard?all=1'))['current']['links'], 'label');

        $this->assertContains('Members', $ownerLinks);
        $this->assertNotContains('Members', $auditorLinks);
    }

    public function test_the_workspace_in_the_url_becomes_the_current_one_and_is_remembered(): void
    {
        $first = Workspace::factory()->create(['name' => 'First']);
        $second = Workspace::factory()->create(['name' => 'Second']);
        $owner = DocumentWorkspace::memberOf($first, WorkspaceRole::Owner);
        WorkspaceMembership::create([
            'workspace_id' => $second->getKey(),
            'user_id' => $owner->getKey(),
            'role' => WorkspaceRole::Owner->value,
        ]);

        $response = $this->actingAs($owner)->get(route('members.index', ['workspace' => $second->public_id]));

        $this->assertSame($second->public_id, $this->navigation($response)['current']['publicId'] ?? null);
        $this->assertSame($second->public_id, session(AppNavigation::SESSION_KEY));

        // Back on a page with no workspace in its URL, the remembered one is still current.
        $this->assertSame(
            $second->public_id,
            $this->navigation($this->actingAs($owner)->get('/dashboard?all=1'))['current']['publicId'] ?? null,
        );
    }

    public function test_a_remembered_workspace_the_person_has_left_is_not_current(): void
    {
        $first = Workspace::factory()->create();
        $other = Workspace::factory()->create();
        $owner = DocumentWorkspace::memberOf($first, WorkspaceRole::Owner);

        $navigation = $this->navigation(
            $this->actingAs($owner)->withSession([AppNavigation::SESSION_KEY => $other->public_id])->get('/dashboard?all=1'),
        );

        $this->assertSame($first->public_id, $navigation['current']['publicId'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function navigation(TestResponse $response): array
    {
        $response->assertOk();

        $this->assertSame(1, preg_match('/data-navigation="([^"]*)"/', (string) $response->getContent(), $match));

        $decoded = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}

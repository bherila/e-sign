<?php

declare(strict_types=1);

namespace Tests\Feature\Preparation;

use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Documents\DocumentIntake;
use App\Domain\Preparation\Documents\Models\Document;
use App\Domain\Preparation\Templates\TemplateService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DocumentWorkspace;
use Tests\Support\FieldSchemaFixture;
use Tests\TestCase;

/**
 * The templates library and template pages: the same routes as the template JSON, answered
 * with a page when a browser asks. Every member may look; only the roles that create templates
 * are offered the actions, and the server refuses them to anybody else regardless.
 */
final class TemplateLibraryPageTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $sender;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');

        $this->workspace = Workspace::factory()->create();
        $this->sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);
        $this->auditor = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Auditor);
    }

    protected function tearDown(): void
    {
        DocumentWorkspace::cleanUp();

        parent::tearDown();
    }

    public function test_a_browser_gets_the_library_page_and_json_is_unchanged(): void
    {
        $this->actingAs($this->auditor)
            ->get($this->url())
            ->assertOk()
            ->assertSee('id="templates-page"', false)
            ->assertSee('data-kind="library"', false);

        $this->actingAs($this->auditor)->getJson($this->url())->assertOk()->assertJsonStructure(['templates']);
    }

    public function test_the_page_offers_management_only_to_roles_that_create_templates(): void
    {
        $this->assertTrue($this->pagePayload($this->sender)['permissions']['manage']);
        $this->assertFalse($this->pagePayload($this->auditor)['permissions']['manage']);

        $this->actingAs($this->auditor)
            ->postJson($this->url(), ['name' => 'Not allowed'])
            ->assertForbidden();
    }

    public function test_the_template_page_shows_the_template_and_a_version_names_its_documents(): void
    {
        $document = $this->intake();
        $service = app(TemplateService::class);
        $template = $service->createTemplate($this->workspace, $this->sender, 'Synthetic NDA', null);
        $service->createDraftVersion($template, $this->sender, $document, FieldSchemaFixture::asArray());

        $this->actingAs($this->auditor)
            ->get($this->url().'/'.$template->public_id)
            ->assertOk()
            ->assertSee('data-kind="show"', false)
            ->assertSee('Synthetic NDA');

        $this->actingAs($this->sender)
            ->getJson($this->url().'/'.$template->public_id.'/versions/1')
            ->assertOk()
            ->assertJsonPath('documents.0.document_id', $document->public_id)
            ->assertJsonPath('documents.0.position', 1);
    }

    public function test_the_pages_starting_schema_is_accepted_as_a_draft(): void
    {
        $document = $this->intake();
        $template = app(TemplateService::class)->createTemplate($this->workspace, $this->sender, 'Synthetic order form', null);

        // What resources/js/parties/parties.ts starterSchema() writes: placeholder addresses on
        // the undeliverable .invalid domain, an approver and a copy, two steps, no fields yet.
        $this->actingAs($this->sender)
            ->postJson($this->url().'/'.$template->public_id.'/versions', [
                'document_id' => $document->public_id,
                'field_schema' => [
                    'schema_version' => '1.2',
                    'document_id' => $document->public_id,
                    'coordinate_space' => ['unit' => 'pt', 'origin' => 'top-left', 'page_box' => 'crop', 'rotation' => 'displayed', 'page_index_base' => 1],
                    'recipients' => [
                        ['id' => 'buyer', 'name' => 'Buyer', 'email' => 'buyer@placeholder.invalid', 'role' => 'Buyer'],
                        ['id' => 'finance', 'name' => 'Finance', 'email' => 'finance@placeholder.invalid', 'role' => 'Finance', 'designation' => 'approver'],
                        ['id' => 'legal', 'name' => 'Legal', 'email' => 'legal@placeholder.invalid', 'role' => 'Legal', 'designation' => 'cc'],
                    ],
                    'signing_order' => [['buyer'], ['finance']],
                    'fields' => [],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'draft');
    }

    public function test_the_navbar_offers_templates_to_every_member(): void
    {
        $html = (string) $this->actingAs($this->auditor)->get($this->url())->getContent();

        $this->assertStringContainsString('Templates', html_entity_decode($html));
    }

    /**
     * @return array<string, mixed>
     */
    private function pagePayload(User $user): array
    {
        $html = (string) $this->actingAs($user)->get($this->url())->assertOk()->getContent();
        $this->assertSame(1, preg_match('/data-page="([^"]*)"/', $html, $match));

        return json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
    }

    private function intake(): Document
    {
        return app(DocumentIntake::class)->intake($this->workspace, $this->sender, DocumentWorkspace::upload('nda-two-signers'));
    }

    private function url(): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/templates';
    }
}

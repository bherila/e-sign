<?php

declare(strict_types=1);

namespace Tests\Feature\Preparation\Drafting;

use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Documents\Models\Document;
use App\Domain\Preparation\Drafting\DraftEscaper;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\Models\DocumentDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DocumentWorkspace;
use Tests\Support\PdfFixtures;
use Tests\TestCase;

/**
 * The drafting HTTP surface: saved drafts, previews, and drafts rendered into documents. The
 * engine is a faked process that "renders" a real fixture PDF, so intake runs for real.
 */
final class DraftHttpTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private Workspace $workspace;

    private User $sender;

    /** @var list<string> */
    private array $sources = [];

    /** The PDF the fake engine writes. */
    private string $fixture = 'single-page-letter';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');

        config([
            'esign.drafting.enabled' => true,
            'esign.drafting.work_path' => sys_get_temp_dir().'/esign-drafting-http-'.bin2hex(random_bytes(4)),
            'esign.drafting.binaries.pandoc' => '/usr/bin/true',
            'esign.drafting.binaries.pdflatex' => '/usr/bin/true',
            'esign.drafting.binaries.prlimit' => '',
            // Stands in for setpriv: the engines are faked, so nothing is confined or run.
            'esign.drafting.binaries.setpriv' => '/usr/bin/true',
            'esign.drafting.latex_passes' => 1,
        ]);

        Process::fake(function (PendingProcess $process) {
            // The confinement probe runs with no render directory and needs only to succeed.
            if ($process->path === null) {
                return Process::result();
            }

            // What the draft became, once per render: Markdown is read by Pandoc and then
            // pdfTeX, so only the first process of a render records it.
            $name = is_file($process->path.'/draft.md') ? 'draft.md' : 'draft.tex';
            $written = (string) file_get_contents($process->path.'/'.$name);

            if (end($this->sources) !== $written) {
                $this->sources[] = $written;
            }

            file_put_contents($process->path.'/draft.pdf', PdfFixtures::bytes($this->fixture));

            return Process::result();
        });

        $this->workspace = Workspace::factory()->create();
        $this->sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);
    }

    protected function tearDown(): void
    {
        @rmdir((string) config('esign.drafting.work_path'));
        DocumentWorkspace::cleanUp();

        parent::tearDown();
    }

    public function test_a_sender_saves_lists_edits_and_deletes_a_draft(): void
    {
        $created = $this->actingAs($this->sender)->postJson($this->url('drafts'), [
            'name' => 'Consulting agreement',
            'format' => 'latex',
            'source' => 'Between {{ client }} and {{ vendor }}; {{ client }}.',
        ])->assertCreated()
            ->assertJsonPath('name', 'Consulting agreement')
            ->assertJsonPath('variables', ['client', 'vendor'])
            ->assertJsonPath('created_by.name', $this->sender->name);

        $id = (string) $created->json('id');

        $this->getJson($this->url('drafts'))
            ->assertOk()
            ->assertJsonPath('drafts.0.id', $id)
            ->assertJsonPath('formats', ['markdown', 'latex']);

        $this->patchJson($this->url('drafts/'.$id), ['source' => '{{ fee }}'])
            ->assertOk()
            ->assertJsonPath('name', 'Consulting agreement')
            ->assertJsonPath('variables', ['fee']);

        $this->deleteJson($this->url('drafts/'.$id))->assertNoContent();
        $this->getJson($this->url('drafts/'.$id))->assertNotFound();
        $this->assertSoftDeleted('document_drafts', ['public_id' => $id]);

        $this->assertSame(
            ['preparation.draft_created', 'preparation.draft_updated', 'preparation.draft_deleted'],
            AuditEvent::query()->where('action', 'like', 'preparation.draft_%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_a_draft_is_checked_before_it_is_saved(): void
    {
        config(['esign.drafting.max_source_bytes' => 10]);

        $this->actingAs($this->sender)->postJson($this->url('drafts'), [
            'name' => '',
            'format' => 'html',
            'source' => str_repeat('x', 11),
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'format', 'source']);
    }

    public function test_an_auditor_reads_drafts_and_changes_or_renders_nothing(): void
    {
        $draft = $this->draft();
        $auditor = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Auditor);

        $this->actingAs($auditor)->getJson($this->url('drafts'))->assertOk();
        $this->getJson($this->url('drafts/'.$draft->public_id))->assertOk();
        $this->postJson($this->url('drafts'), ['name' => 'x', 'format' => 'latex', 'source' => 'x'])->assertForbidden();
        $this->patchJson($this->url('drafts/'.$draft->public_id), ['name' => 'y'])->assertForbidden();
        $this->deleteJson($this->url('drafts/'.$draft->public_id))->assertForbidden();
        $this->postJson($this->url('drafts/preview'), ['draft_id' => $draft->public_id, 'values' => ['client' => 'A']])->assertForbidden();
        $this->postJson($this->url('drafts/render'), ['draft_id' => $draft->public_id, 'values' => ['client' => 'A']])->assertForbidden();

        // Listing asks once whether the kernel can confine a render (no directory); no engine ran.
        Process::assertDidntRun(fn (PendingProcess $process): bool => $process->path !== null);
    }

    public function test_another_workspaces_draft_is_not_found(): void
    {
        $other = Workspace::factory()->create();
        $theirs = DocumentDraft::query()->create(['workspace_id' => $other->getKey(), 'name' => 'Theirs', 'format' => 'latex', 'source' => 'x']);

        $this->actingAs($this->sender)->getJson($this->url('drafts/'.$theirs->public_id))->assertNotFound();
        $this->postJson($this->url('drafts/render'), ['draft_id' => $theirs->public_id, 'values' => []])->assertNotFound();
        $this->getJson('/workspaces/'.$other->public_id.'/drafts')->assertNotFound();

        Process::assertNothingRan();
    }

    public function test_a_preview_is_the_pdf_and_keeps_nothing(): void
    {
        $response = $this->actingAs($this->sender)->postJson($this->url('drafts/preview'), [
            'format' => 'markdown',
            'source' => 'Dear {{ name }},',
            'values' => ['name' => 'R&D *Ltd*'],
        ]);

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(PdfFixtures::bytes('single-page-letter'), $response->getContent());
        $this->assertSame(['Dear R\\&D \\*Ltd\\*,'], $this->sources);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_a_saved_draft_renders_into_a_document_attributed_to_the_sender(): void
    {
        $draft = $this->draft();

        $response = $this->actingAs($this->sender)->postJson($this->url('drafts/render'), [
            'draft_id' => $draft->public_id,
            'values' => ['client' => 'Acme & Co'],
            'title' => 'Acme engagement',
        ]);

        $response->assertCreated()
            ->assertJsonPath('title', 'Acme engagement')
            ->assertJsonPath('status', 'ready');

        $this->assertSame(['Engagement for Acme \\& Co.'], $this->sources);

        $document = Document::query()->sole();
        $this->assertSame($this->sender->getKey(), $document->uploaded_by);

        $event = AuditEvent::query()->where('action', 'preparation.document_drafted')->sole();
        $this->assertSame($draft->public_id, $event->payload['draft_id']);
        $this->assertSame('latex', $event->payload['format']);
        $this->assertSame('pdflatex', $event->payload['engine']);
        $this->assertSame(['client'], $event->payload['variables']);
        $this->assertSame(hash('sha256', PdfFixtures::bytes('single-page-letter')), $event->payload['rendered_sha256']);
        $this->assertTrue(AuditEvent::query()->where('action', 'preparation.document_uploaded')->exists());
    }

    public function test_an_unsaved_source_renders_and_names_no_draft(): void
    {
        $this->actingAs($this->sender)->postJson($this->url('drafts/render'), [
            'format' => 'latex',
            'source' => 'Hello {{ who }}',
            'values' => ['who' => 'world'],
        ])->assertCreated()->assertJsonPath('title', 'Draft');

        $this->assertNull(AuditEvent::query()->where('action', 'preparation.document_drafted')->sole()->payload['draft_id']);
    }

    public function test_a_source_and_its_values_keep_their_edges_and_a_name_is_trimmed(): void
    {
        // Four leading spaces are a Markdown code block, and a value's leading spaces and line
        // breaks are kept on purpose: the global TrimStrings must not reach them.
        $this->actingAs($this->sender)->postJson($this->url('drafts/preview'), [
            'format' => 'markdown',
            'source' => "    indented code\n\n{{ address }} ",
            'values' => ['address' => "  1 Main St\nSpringfield "],
        ])->assertOk();

        $this->assertSame(
            ["    indented code\n\n".DraftEscaper::escape(DraftFormat::Markdown, "  1 Main St\nSpringfield ").' '],
            $this->sources,
        );

        $this->postJson($this->url('drafts'), ['name' => '  Letter  ', 'format' => 'markdown', 'source' => "    code\n"])
            ->assertCreated()
            ->assertJsonPath('name', 'Letter')
            ->assertJsonPath('source', "    code\n");
    }

    public function test_a_rendered_pdf_that_preflight_refuses_answers_with_its_reasons(): void
    {
        $this->fixture = 'encrypted-aes128';

        $response = $this->actingAs($this->sender)->postJson($this->url('drafts/render'), [
            'format' => 'latex',
            'source' => 'Hello',
            'values' => [],
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('message', 'The rendered PDF was not accepted for preparation.')
            ->assertJsonPath('document.status', 'preflight_failed');

        $errors = $response->json('errors');
        $this->assertNotEmpty($errors);
        $this->assertSame(['reject'], array_values(array_unique(array_column($errors, 'severity'))));
        $this->assertIsString($errors[0]['message']);
    }

    public function test_a_draft_id_and_a_source_together_are_refused(): void
    {
        $this->actingAs($this->sender)->postJson($this->url('drafts/render'), [
            'draft_id' => $this->draft()->public_id,
            'format' => 'latex',
            'source' => 'something else',
            'values' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors(['draft_id']);

        Process::assertNothingRan();
    }

    public function test_missing_unknown_and_empty_values_are_refused_by_name_before_anything_runs(): void
    {
        $draft = $this->draft();

        $this->actingAs($this->sender)->postJson($this->url('drafts/render'), ['draft_id' => $draft->public_id, 'values' => []])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'variables_missing')
            ->assertJsonPath('details.variables', ['client']);

        $this->postJson($this->url('drafts/render'), ['draft_id' => $draft->public_id, 'values' => ['client' => 'A', 'clinet' => 'B']])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'variables_unknown')
            ->assertJsonPath('details.variables', ['clinet']);

        $this->postJson($this->url('drafts/render'), ['draft_id' => $draft->public_id, 'values' => ['client' => '']])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'value_invalid')
            ->assertJsonPath('details.variable', 'client');

        Process::assertNothingRan();
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_drafting_switched_off_is_a_503_naming_the_switch(): void
    {
        config(['esign.drafting.enabled' => false]);

        $this->actingAs($this->sender)->getJson($this->url('drafts'))->assertOk()->assertJsonPath('formats', []);

        $this->postJson($this->url('drafts/preview'), ['format' => 'latex', 'source' => 'x', 'values' => []])
            ->assertStatus(503)
            ->assertJsonPath('code', 'engine_unavailable');

        Process::assertNothingRan();
    }

    public function test_the_compose_page_offers_drafting_only_where_it_renders(): void
    {
        $this->actingAs($this->sender);
        $this->assertSame(['markdown', 'latex'], $this->composePage()['drafting']['formats']);
        $this->assertStringEndsWith('/drafts/render', $this->composePage()['urls']['draftsRender']);

        config(['esign.drafting.enabled' => false]);
        $this->assertSame([], $this->composePage()['drafting']['formats']);
    }

    public function test_the_compose_page_offers_no_drafting_where_the_kernel_cannot_confine_it(): void
    {
        Process::fake(fn () => Process::result(errorOutput: "setpriv: landlock_create_ruleset failed: Function not implemented\n", exitCode: 1));
        $this->actingAs($this->sender);

        $this->assertSame([], $this->composePage()['drafting']['formats']);
    }

    /**
     * @return array<string, mixed>
     */
    private function composePage(): array
    {
        $html = (string) $this->get('/workspaces/'.$this->workspace->public_id.'/agreements/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="compose-agreement" data-page="([^"]*)"/', $html, $m));

        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }

    private function draft(): DocumentDraft
    {
        return DocumentDraft::query()->create([
            'workspace_id' => $this->workspace->getKey(),
            'name' => 'Engagement letter',
            'format' => 'latex',
            'source' => 'Engagement for {{ client }}.',
            'created_by' => $this->sender->getKey(),
        ]);
    }

    private function url(string $path): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/'.$path;
    }
}

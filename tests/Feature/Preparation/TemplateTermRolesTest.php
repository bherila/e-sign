<?php

declare(strict_types=1);

namespace Tests\Feature\Preparation;

use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Documents\DocumentIntake;
use App\Domain\Preparation\Documents\Models\Document;
use App\Domain\Preparation\Templates\Models\Template;
use App\Domain\Preparation\Templates\Models\TemplateVersion;
use App\Domain\Preparation\Templates\TemplateService;
use App\Domain\Signing\Envelopes\EnvelopeSourceSnapshot;
use App\Domain\Signing\Exceptions\InvalidEnvelopeSnapshot;
use App\Domain\Signing\Models\Envelope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DocumentWorkspace;
use Tests\Support\FieldSchemaFixture;
use Tests\Support\NativeApiScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * Template field term roles (issue #230): which field's value is which contract term.
 *
 * Checked against the field set (a field that exists, of a type that can carry the role, no role
 * twice), stored with the version and frozen when it is published, shown wherever a version is
 * read, and copied onto every envelope created from it. What happens to the values when that
 * envelope completes is tests/Feature/Contracts/ContractFieldTermsTest.php.
 */
final class TemplateTermRolesTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    private const ROLES = [
        'agreement_effective_date' => 'effective_date',
        'buyer_confidentiality_ack' => 'auto_renew',
        'counterparty_notes' => 'notice_period_days',
    ];

    private Workspace $workspace;

    private User $sender;

    private Document $document;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');

        $this->workspace = Workspace::factory()->create();
        $this->sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);
        $this->document = app(DocumentIntake::class)->intake($this->workspace, $this->sender, DocumentWorkspace::upload('nda-two-signers'));
    }

    protected function tearDown(): void
    {
        DocumentWorkspace::cleanUp();

        parent::tearDown();
    }

    public function test_a_draft_stores_its_roles_and_every_read_shows_them(): void
    {
        $template = $this->template();

        $created = $this->actingAs($this->sender)->post($this->versionsUrl($template), [
            'document_id' => $this->document->public_id,
            'field_schema' => FieldSchemaFixture::asArray(),
            'term_roles' => self::ROLES,
        ], self::JSON)->assertCreated();
        $this->assertEquals(self::ROLES, $created->json('term_roles'));

        $version = TemplateVersion::query()->sole();
        $this->assertEquals(self::ROLES, $version->term_roles);

        $this->actingAs($this->sender)->get($this->versionsUrl($template).'/1', self::JSON)
            ->assertOk()
            ->assertJsonPath('term_roles.counterparty_notes', 'notice_period_days');

        $editor = $this->actingAs($this->sender)
            ->get($this->versionsUrl($template).'/1/editor')
            ->assertOk()
            ->viewData('editor');
        $this->assertEquals(self::ROLES, (array) $editor['term_roles']);

        $drafted = AuditEvent::query()->where('action', 'preparation.template_version_drafted')->sole();
        $this->assertEquals(self::ROLES, $drafted->payload['term_roles']);

        // A version without roles says so with an empty object, not a missing key.
        $this->actingAs($this->sender)->post($this->versionsUrl($template), [
            'document_id' => $this->document->public_id,
            'field_schema' => FieldSchemaFixture::asArray(),
        ], self::JSON)
            ->assertCreated()
            ->assertJsonPath('term_roles', []);
        $this->assertNull(TemplateVersion::query()->where('version', 2)->sole()->term_roles);
    }

    public function test_a_role_is_refused_on_a_field_type_that_cannot_carry_it(): void
    {
        $template = $this->template();

        $refusals = [
            // A date role needs the date a party enters: not a signature, free text, or the
            // signing date the service fills in.
            'buyer_signature' => 'term_end',
            'counterparty_notes' => 'effective_date',
            'counterparty_signed_at' => 'termination_effective_date',
            // A whole number needs a text field; a boolean needs a checkbox.
            'buyer_confidentiality_ack' => 'renewal_term_months',
            'agreement_effective_date' => 'auto_renew',
            'buyer_printed_name' => 'notice_period_days',
        ];

        foreach ($refusals as $fieldId => $role) {
            $response = $this->actingAs($this->sender)->post($this->versionsUrl($template), [
                'document_id' => $this->document->public_id,
                'field_schema' => FieldSchemaFixture::asArray(),
                'term_roles' => [$fieldId => $role],
            ], self::JSON)
                ->assertStatus(422)
                ->assertJsonPath('term_role_errors.0.code', 'term_role_field_type')
                ->assertJsonPath('term_role_errors.0.field_id', $fieldId);

            $this->assertArrayHasKey('term_roles.'.$fieldId, (array) $response->json('errors'), $fieldId);
            $this->assertStringContainsString($role, (string) $response->json('term_role_errors.0.message'));
        }

        $this->assertSame(0, TemplateVersion::query()->count());
    }

    public function test_a_duplicate_role_an_unknown_field_an_unknown_role_and_a_bad_shape_are_refused_together(): void
    {
        $template = $this->template();
        $schema = FieldSchemaFixture::asArray();
        $schema['fields'][] = [
            'id' => 'renewal_date',
            'recipient_id' => 'counterparty',
            'type' => 'agreement_date',
            'page' => 1,
            'rect' => ['x' => 400, 'y' => 130, 'width' => 140, 'height' => 18],
            'required' => false,
            'read_only' => false,
        ];

        $response = $this->actingAs($this->sender)->post($this->versionsUrl($template), [
            'document_id' => $this->document->public_id,
            'field_schema' => $schema,
            'term_roles' => [
                'agreement_effective_date' => 'term_end',
                'renewal_date' => 'term_end',
                'no_such_field' => 'effective_date',
                'counterparty_notes' => 'renewal_term',
            ],
        ], self::JSON)->assertStatus(422);

        $this->assertEquals([
            'renewal_date' => 'duplicate_term_role',
            'no_such_field' => 'unknown_field',
            'counterparty_notes' => 'unknown_term_role',
        ], array_column((array) $response->json('term_role_errors'), 'code', 'field_id'));

        $this->actingAs($this->sender)->post($this->versionsUrl($template), [
            'document_id' => $this->document->public_id,
            'field_schema' => $schema,
            'term_roles' => 'term_end',
        ], self::JSON)
            ->assertStatus(422);

        // A list reads as fields "0" and "1", which this field set does not have.
        $list = $this->actingAs($this->sender)->post($this->versionsUrl($template), [
            'document_id' => $this->document->public_id,
            'field_schema' => $schema,
            'term_roles' => ['term_end', 'effective_date'],
        ], self::JSON)->assertStatus(422);
        $this->assertEquals(['0' => 'unknown_field', '1' => 'unknown_field'], array_column((array) $list->json('term_role_errors'), 'code', 'field_id'));

        $this->assertSame(0, TemplateVersion::query()->count());
    }

    public function test_patching_changes_keeps_drops_and_clears_roles(): void
    {
        $template = $this->template();
        $this->draft($template, self::ROLES);
        $url = $this->versionsUrl($template).'/1';

        // Saying nothing about roles leaves them alone.
        $kept = $this->actingAs($this->sender)->patch($url, ['render_settings' => ['signature_appearance' => 'drawn']], self::JSON)->assertOk();
        $this->assertEquals(self::ROLES, $kept->json('term_roles'));

        // The editor sends both; a refused role refuses the save.
        $this->actingAs($this->sender)->patch($url, [
            'field_schema' => FieldSchemaFixture::asArray(),
            'term_roles' => ['buyer_signature' => 'term_end'],
        ], self::JSON)->assertStatus(422);
        $this->assertEquals(self::ROLES, TemplateVersion::query()->sole()->term_roles);

        // A field set without a role's field keeps the others and says which it let go.
        $schema = SigningFixtures::removeField(FieldSchemaFixture::asArray(), 'counterparty_notes');
        $pruned = $this->actingAs($this->sender)->patch($url, ['field_schema' => $schema], self::JSON)->assertOk();
        $this->assertEquals([
            'agreement_effective_date' => 'effective_date',
            'buyer_confidentiality_ack' => 'auto_renew',
        ], $pruned->json('term_roles'));

        $updated = AuditEvent::query()->where('action', 'preparation.template_version_updated')->latest('id')->first();
        $this->assertEquals(['counterparty_notes' => 'notice_period_days'], $updated?->payload['term_roles_dropped']);
        $this->assertContains('term_roles', $updated?->payload['changed']);

        $this->actingAs($this->sender)->patch($url, ['term_roles' => null], self::JSON)
            ->assertOk()
            ->assertJsonPath('term_roles', []);
        $this->assertNull(TemplateVersion::query()->sole()->term_roles);
    }

    public function test_a_role_on_a_numeric_field_id_survives_a_field_set_change(): void
    {
        // PHP stores a numeric string key ("123") as an integer: the roles must still be read
        // as field ids when a changed field set is checked against them.
        $schema = $this->rolesSchema();
        $schema['fields'][1]['id'] = '123';

        $template = $this->template();
        app(TemplateService::class)->createDraftVersion($template, $this->sender, $this->document, $schema, termRoles: ['123' => 'effective_date']);

        $schema['fields'] = array_values(array_filter($schema['fields'], static fn (array $field): bool => $field['id'] !== 'notice_days'));

        $this->actingAs($this->sender)
            ->patch($this->versionsUrl($template).'/1', ['field_schema' => $schema], self::JSON)
            ->assertOk()
            ->assertJsonPath('term_roles', ['123' => 'effective_date']);
    }

    public function test_roles_on_fields_named_from_zero_are_accepted(): void
    {
        // {"0": ..., "1": ...} decodes to the same PHP array as a JSON list.
        $schema = $this->rolesSchema();
        $schema['fields'][1]['id'] = '0';
        $schema['fields'][2]['id'] = '1';

        $template = $this->template();

        $created = $this->actingAs($this->sender)->postJson($this->versionsUrl($template), [
            'document_id' => $this->document->public_id,
            'field_schema' => $schema,
            'term_roles' => ['0' => 'effective_date', '1' => 'notice_period_days'],
        ])->assertCreated();

        // Still an object on the way out.
        $this->assertStringContainsString('"term_roles":{"0":"effective_date","1":"notice_period_days"}', (string) $created->getContent());

        $this->assertEquals(['0' => 'effective_date', '1' => 'notice_period_days'], TemplateVersion::query()->sole()->termRoles()->toArray());
    }

    public function test_roles_are_part_of_the_published_version_and_cannot_change_after(): void
    {
        $template = $this->template();
        $version = $this->draft($template, self::ROLES);

        $published = $this->actingAs($this->sender)->post($this->versionsUrl($template).'/1/publish', [], self::JSON)
            ->assertOk()
            ->assertJsonPath('status', 'published');
        $this->assertEquals(self::ROLES, $published->json('term_roles'));

        $this->actingAs($this->sender)->patch($this->versionsUrl($template).'/1', ['term_roles' => null], self::JSON)
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_published');

        $stored = $version->fresh();
        $this->assertNotNull($stored);
        $this->assertEquals(self::ROLES, $stored->term_roles);
        $this->assertEquals(self::ROLES, $stored->snapshotForEnvelope()['field_term_roles']);

        $event = AuditEvent::query()->where('action', 'preparation.template_version_published')->sole();
        $this->assertEquals(self::ROLES, $event->payload['term_roles']);
    }

    public function test_an_envelope_created_from_the_template_copies_the_roles_and_the_native_api_shows_them(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $scenario = NativeApiScenario::create();
        $schema = $this->rolesSchema();
        $roles = ['start_date' => 'effective_date', 'notice_days' => 'notice_period_days'];

        $version = $scenario->publishedTemplateVersion($schema, published: false);
        $version->term_roles = $roles;
        $version->published_at = CarbonImmutable::now();
        $version->save();
        $template = $version->template()->sole();
        $template->current_version_id = $version->getKey();
        $template->save();

        $headers = NativeApiScenario::headers($scenario->credential([Scope::TemplatesRead, Scope::EnvelopesWrite, Scope::EnvelopesRead]));

        $read = $this->getJson('/api/v1/templates/'.$template->public_id, $headers)
            ->assertOk()
            ->assertJsonPath('versions.0.term_roles.start_date', 'effective_date');
        $this->assertEquals($roles, $read->json('current_version.term_roles'));

        $id = $this->postJson('/api/v1/envelopes', [
            'template_version_id' => $version->public_id,
            'title' => 'Synthetic services agreement',
            'recipients' => [['id' => 'signer', 'name' => 'Sol Signer', 'email' => 'sol@signer.example.test']],
        ], $headers)->assertCreated()->json('id');

        $envelope = Envelope::query()->where('public_id', $id)->sole();
        $this->assertEquals($roles, $envelope->field_term_roles);
        $this->assertEquals($roles, $envelope->fieldTermRoles()->toArray());

        // A copied role is part of the snapshot, like the field set it describes.
        $this->expectException(\RuntimeException::class);
        $envelope->field_term_roles = null;
        $envelope->save();
    }

    public function test_a_snapshot_whose_roles_do_not_fit_its_field_set_is_refused(): void
    {
        $scenario = NativeApiScenario::create();

        try {
            EnvelopeSourceSnapshot::fromArray($scenario->signing->snapshotArray([
                'field_schema' => $this->rolesSchema(),
                'field_term_roles' => ['signer_signature' => 'term_end'],
            ]));
            $this->fail('A role on a signature was accepted.');
        } catch (InvalidEnvelopeSnapshot $refused) {
            $this->assertStringContainsString('field_term_roles', $refused->getMessage());
        }

        // An envelope from a document has no roles unless it is given them.
        $this->assertTrue($scenario->signing->snapshot()->fieldTermRoles->isEmpty());
    }

    private function template(): Template
    {
        return app(TemplateService::class)->createTemplate($this->workspace, $this->sender, 'Synthetic services agreement');
    }

    /**
     * @param  array<string, string>  $roles
     */
    private function draft(Template $template, array $roles): TemplateVersion
    {
        return app(TemplateService::class)->createDraftVersion(
            $template,
            $this->sender,
            $this->document,
            FieldSchemaFixture::asArray(),
            termRoles: $roles,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rolesSchema(): array
    {
        $schema = SigningFixtures::singleSigner();

        foreach ([['start_date', 'agreement_date', 100], ['notice_days', 'text', 130]] as [$id, $type, $y]) {
            $schema['fields'][] = [
                'id' => $id,
                'recipient_id' => 'signer',
                'type' => $type,
                'page' => 1,
                'rect' => ['x' => 60, 'y' => $y, 'width' => 120, 'height' => 12],
                'required' => false,
                'read_only' => false,
            ];
        }

        return $schema;
    }

    private function versionsUrl(Template $template): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/templates/'.$template->public_id.'/versions';
    }
}

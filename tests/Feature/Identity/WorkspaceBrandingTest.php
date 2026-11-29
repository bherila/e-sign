<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Identity\Branding\Brand;
use App\Domain\Identity\Branding\BrandResolver;
use App\Domain\Identity\Branding\LogoStore;
use App\Domain\Identity\Branding\WorkspaceBranding;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Mail\InvitationMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DocumentWorkspace;
use Tests\Support\GuestSigningScenario;
use Tests\TestCase;

/**
 * A workspace's branding: who may change it, what is accepted, and where it shows.
 *
 * The properties worth pinning are the ones that keep branding presentation-only and safe: a
 * logo is decided from its bytes and re-encoded; mail keeps the deployment's From *address*; a
 * guest refusal page never shows a workspace's brand, so it cannot tell a valid link from an
 * invalid one.
 */
final class WorkspaceBrandingTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['app.name' => 'Synthetic eSign']);

        $this->workspace = Workspace::factory()->create(['name' => 'Synthetic Workspace']);
        $this->owner = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Owner);
    }

    // ------------------------------------------------------------------ who may change it

    public function test_owners_and_administrators_reach_the_page_and_nobody_else_does(): void
    {
        $admin = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Admin);
        $sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);

        $this->actingAs($this->owner)->get($this->settingsUrl())->assertOk()->assertSee('id="workspace-settings"', false);
        $this->actingAs($admin)->getJson($this->settingsUrl())->assertOk()->assertJsonPath('preview.name', 'Synthetic Workspace');
        $this->actingAs($sender)->getJson($this->settingsUrl())->assertForbidden();
        $this->actingAs(User::factory()->create())->getJson($this->settingsUrl())->assertNotFound();
        auth()->logout();
        $this->putJson($this->settingsUrl('/branding'), $this->values())->assertUnauthorized();
    }

    public function test_a_sender_cannot_change_the_branding(): void
    {
        $sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);

        $this->actingAs($sender)->putJson($this->settingsUrl('/branding'), $this->values(['display_name' => 'Hijacked']))->assertForbidden();
        $this->assertNull(WorkspaceBranding::query()->first());
    }

    // ------------------------------------------------------------------ what is accepted

    public function test_saving_sets_overrides_and_a_blank_value_restores_the_default(): void
    {
        $this->actingAs($this->owner)
            ->putJson($this->settingsUrl('/branding'), $this->values([
                'display_name' => 'Synthetic Legal',
                'email_from_name' => 'Synthetic Legal Team',
                'email_reply_to' => 'legal@example.test',
                'support_text' => "Questions? Contact legal@example.test\nWeekdays only.",
            ]))
            ->assertOk()
            ->assertJsonPath('preview.name', 'Synthetic Legal')
            ->assertJsonPath('preview.emailFromName', 'Synthetic Legal Team')
            ->assertJsonPath('preview.emailReplyTo', 'legal@example.test');

        $this->assertDatabaseHas('esign_audit_events', ['action' => 'identity.workspace_branding_updated']);

        $this->actingAs($this->owner)
            ->putJson($this->settingsUrl('/branding'), $this->values(['display_name' => '   ']))
            ->assertOk()
            ->assertJsonPath('branding.displayName', null)
            ->assertJsonPath('preview.name', 'Synthetic Workspace');
    }

    public function test_control_characters_and_a_bad_reply_address_are_refused(): void
    {
        $this->actingAs($this->owner)
            ->putJson($this->settingsUrl('/branding'), $this->values(['email_from_name' => "Legal\r\nBcc: x@example.test"]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email_from_name');

        $this->actingAs($this->owner)
            ->putJson($this->settingsUrl('/branding'), $this->values(['email_reply_to' => 'not an address']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email_reply_to');
    }

    public function test_a_logo_is_decided_from_its_bytes_reencoded_and_served_by_digest(): void
    {
        $response = $this->actingAs($this->owner)
            ->post($this->settingsUrl('/branding/logo'), ['logo' => $this->png('logo.png')], ['Accept' => 'application/json'])
            ->assertOk();

        $url = (string) $response->json('branding.logo.url');
        $branding = WorkspaceBranding::query()->firstOrFail();

        $this->assertSame('image/png', $branding->logo_mime_type);
        $this->assertSame(120, $branding->logo_width);
        $this->assertStringEndsWith('/branding/logos/'.$branding->logo_sha256.'.png', $url);
        Storage::disk('documents')->assertExists((string) $branding->logo_storage_key);
        $this->assertSame($branding->logo_sha256, hash('sha256', (string) Storage::disk('documents')->get((string) $branding->logo_storage_key)));

        // Served without a session, as the type it is, and never as anything a browser would sniff.
        auth()->logout();
        $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // The wrong extension, or a digest nobody names, is absent.
        $this->get(str_replace('.png', '.jpg', $url))->assertNotFound();
        $this->get('/branding/logos/'.str_repeat('a', 64).'.png')->assertNotFound();
    }

    public function test_something_that_is_not_an_image_is_refused_whatever_it_is_called(): void
    {
        $fake = UploadedFile::fake()->createWithContent('logo.png', "<svg xmlns='http://www.w3.org/2000/svg'><script>alert(1)</script></svg>");

        $this->actingAs($this->owner)
            ->post($this->settingsUrl('/branding/logo'), ['logo' => $fake], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('logo');

        $this->assertNull(WorkspaceBranding::query()->first());
    }

    public function test_an_oversized_image_is_refused_before_it_is_decoded(): void
    {
        config(['esign.branding.logo_max_width' => 100]);

        $this->actingAs($this->owner)
            ->post($this->settingsUrl('/branding/logo'), ['logo' => $this->png('wide.png', 120, 40)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.logo.0', 'The logo is 120×40 pixels. Use one no larger than 100×1000.');
    }

    public function test_removing_the_logo_forgets_it(): void
    {
        $this->actingAs($this->owner)->post($this->settingsUrl('/branding/logo'), ['logo' => $this->png('logo.png')], ['Accept' => 'application/json'])->assertOk();
        $key = (string) WorkspaceBranding::query()->firstOrFail()->logo_storage_key;

        $this->actingAs($this->owner)->deleteJson($this->settingsUrl('/branding/logo'))->assertOk()->assertJsonPath('branding.logo', null);

        $this->assertFalse(WorkspaceBranding::query()->firstOrFail()->hasLogo());
        Storage::disk('documents')->assertMissing($key);
    }

    // ------------------------------------------------------------------ where it shows

    public function test_a_resolved_invitation_shows_the_brand_and_a_refused_link_does_not(): void
    {
        $scenario = GuestSigningScenario::sent();
        WorkspaceBranding::query()->create([
            'workspace_id' => $scenario->envelope->workspace_id,
            'display_name' => 'Synthetic Legal',
            'support_text' => 'Questions? Contact legal@example.test',
        ]);

        $this->get(GuestSigningScenario::landingUrl($scenario->invite()))
            ->assertOk()
            ->assertSee('Synthetic Legal')
            ->assertSee('Questions? Contact legal@example.test');

        // An invalid token for the same envelope: the deployment's brand, nothing of the workspace's.
        $this->get('/sign/'.$scenario->envelope->public_id.'/'.str_repeat('0', 43))
            ->assertDontSee('Synthetic Legal')
            ->assertDontSee('legal@example.test');
    }

    public function test_mail_keeps_the_deployment_address_and_takes_the_workspace_name_and_reply_to(): void
    {
        config(['mail.from.address' => 'noreply@esign.example.test']);

        WorkspaceBranding::query()->create([
            'workspace_id' => $this->workspace->getKey(),
            'display_name' => 'Synthetic Legal',
            'email_from_name' => 'Synthetic Legal Team',
            'email_reply_to' => 'legal@example.test',
            'support_text' => 'Questions? Contact legal@example.test',
        ]);

        $brand = app(BrandResolver::class)->forWorkspace($this->workspace);
        $mail = (new InvitationMail(new MailContext(
            recipientName: 'Example Buyer',
            senderName: $brand->name,
            agreementTitle: 'Synthetic NDA',
            actionUrl: 'https://esign.example.test/sign/x/y',
        )))->withBrand($brand, app(LogoStore::class));

        $mail->assertFrom('noreply@esign.example.test', 'Synthetic Legal Team');
        $mail->assertHasReplyTo('legal@example.test');
        $mail->assertSeeInHtml('Synthetic Legal');
        $mail->assertSeeInHtml('Questions? Contact legal@example.test');
        $mail->assertSeeInHtml('Sent by Synthetic eSign on behalf of Synthetic Legal.');
        $mail->assertSeeInText('Questions? Contact legal@example.test');
    }

    public function test_branding_text_cannot_inject_markdown_into_mail(): void
    {
        WorkspaceBranding::query()->create([
            'workspace_id' => $this->workspace->getKey(),
            'display_name' => '![x](https://tracker.example.test/pixel.png)',
            'support_text' => '[Click here](https://phish.example.test)',
        ]);

        $brand = app(BrandResolver::class)->forWorkspace($this->workspace);
        $mail = (new InvitationMail(new MailContext(
            recipientName: 'Example Buyer',
            senderName: 'Synthetic Workspace',
            agreementTitle: 'Synthetic NDA',
            actionUrl: 'https://esign.example.test/sign/x/y',
        )))->withBrand($brand, app(LogoStore::class));

        $html = $mail->render();

        $this->assertStringNotContainsString('<img src="https://tracker.example.test', $html);
        $this->assertStringNotContainsString('href="https://phish.example.test"', $html);
        $this->assertStringNotContainsString('tracker.example.test/pixel.png"', $html);
    }

    public function test_without_a_workspace_brand_mail_is_the_deployments(): void
    {
        $mail = new InvitationMail(new MailContext(
            recipientName: 'Example Buyer',
            senderName: 'Synthetic Workspace',
            agreementTitle: 'Synthetic NDA',
            actionUrl: 'https://esign.example.test/sign/x/y',
        ));

        $mail->assertSeeInHtml('Sent by Synthetic eSign.');
        $mail->assertDontSeeInHtml('on behalf of');
    }

    public function test_the_resolver_falls_back_to_the_workspace_and_then_the_product(): void
    {
        $resolver = app(BrandResolver::class);

        $this->assertSame('Synthetic Workspace', $resolver->forWorkspace($this->workspace)->name);
        $this->assertSame('Synthetic eSign', $resolver->forWorkspace(null)->name);
        $this->assertInstanceOf(Brand::class, $resolver->deployment());
        $this->assertFalse($resolver->deployment()->isWorkspaceBrand());
    }

    /**
     * @param  array<string, string|null>  $overrides
     * @return array<string, string|null>
     */
    private function values(array $overrides = []): array
    {
        return array_replace([
            'display_name' => null,
            'email_from_name' => null,
            'email_reply_to' => null,
            'support_text' => null,
        ], $overrides);
    }

    private function png(string $name, int $width = 120, int $height = 40): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 60, 90));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function settingsUrl(string $suffix = ''): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/settings'.$suffix;
    }
}

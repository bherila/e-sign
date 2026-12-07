<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Native;

use App\Domain\Contracts\Lifecycle\NoticeRecorder;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractImportUpload;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * What the REST API gained so the MCP write tools could stay one REST operation each
 * (docs/api/native-v1.md): resending one recipient's invitation, renaming a draft, the fields a
 * template lets the sender fill, where a person opens an envelope, and a notice letter named by
 * an upload rather than sent inline. Also: a credential's send and cancel are audited.
 */
final class NativeApiAgentAdditionsTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private IssuedServiceCredential $issued;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC', 'esign.signing.resend_cooldown_minutes' => 10]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
        $this->issued = $this->scenario->credential([Scope::EnvelopesRead, Scope::EnvelopesWrite, Scope::TemplatesRead, Scope::ContractsWrite, Scope::ContractsRead]);
    }

    // ------------------------------------------------------------------ resend an invitation

    public function test_the_recipient_being_waited_on_is_sent_a_fresh_invitation(): void
    {
        $envelope = $this->sent();
        $buyer = $this->scenario->signing->recipient($envelope, 'buyer');
        $this->travel(11)->minutes();

        $this->postJson($this->resendUrl($envelope, $buyer), [], $this->headers())
            ->assertOk()
            ->assertJsonPath('id', $envelope->public_id)
            ->assertJsonPath('state', 'sent')
            ->assertJsonPath('recipients.0.id', $buyer->public_id);

        $this->assertSame(1, $this->invitationsTo($buyer));

        $resent = AuditEvent::query()->where('action', 'delivery.invitation.resent')->sole();
        $this->assertSame('system', $resent->actor_type);
        $this->assertStringStartsWith('integration.native credential ', (string) $resent->actor_label);
        $this->assertArrayNotHasKey('via', $resent->payload ?? []);
    }

    public function test_inside_the_cooldown_it_is_too_soon_and_says_when_to_retry(): void
    {
        $envelope = $this->sent();
        $buyer = $this->scenario->signing->recipient($envelope, 'buyer');
        $this->travel(11)->minutes();

        $this->postJson($this->resendUrl($envelope, $buyer), [], $this->headers())->assertOk();

        $this->postJson($this->resendUrl($envelope, $buyer), [], $this->headers())
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'too_many_requests')
            ->assertJsonPath('error.details.reason', 'too_soon')
            ->assertJsonPath('error.details.retry_after_seconds', 600);

        $this->assertSame(1, $this->invitationsTo($buyer));
    }

    public function test_a_recipient_not_being_waited_on_or_a_closed_envelope_is_a_conflict(): void
    {
        $envelope = $this->sent();
        $seller = $this->scenario->signing->recipient($envelope, 'seller');

        $this->postJson($this->resendUrl($envelope, $seller), [], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.details.reason', 'not_waiting');

        $this->postJson('/api/v1/envelopes/'.$envelope->public_id.'/cancel', ['reason' => 'Synthetic withdrawal'], $this->headers())->assertOk();
        $buyer = $this->scenario->signing->recipient($envelope, 'buyer');

        $this->postJson($this->resendUrl($envelope, $buyer), [], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_open');

        $this->assertSame(0, OutboundMail::query()->where('kind', MailKind::Invitation->value)->count());
    }

    public function test_a_recipient_of_another_envelope_or_workspace_is_not_found(): void
    {
        $envelope = $this->sent();
        $other = $this->sent();
        $theirs = $this->scenario->signing->recipient($other, 'buyer');

        $this->postJson($this->resendUrl($envelope, $theirs), [], $this->headers())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $foreign = NativeApiScenario::create()->credential([Scope::EnvelopesWrite]);
        $this->postJson($this->resendUrl($envelope, $this->scenario->signing->recipient($envelope, 'buyer')), [], NativeApiScenario::headers($foreign))
            ->assertNotFound();
    }

    public function test_resending_needs_envelopes_write(): void
    {
        $envelope = $this->sent();
        $reader = $this->scenario->credential([Scope::EnvelopesRead]);

        $this->postJson($this->resendUrl($envelope, $this->scenario->signing->recipient($envelope, 'buyer')), [], NativeApiScenario::headers($reader))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    // ------------------------------------------------------------------ a draft's title, its console link

    public function test_a_draft_is_renamed_and_a_sent_envelope_is_not(): void
    {
        $draft = $this->draft();

        $this->patchJson('/api/v1/envelopes/'.$draft, ['title' => '  Synthetic renamed agreement  '], $this->headers())
            ->assertOk()
            ->assertJsonPath('title', 'Synthetic renamed agreement');

        $updated = AuditEvent::query()->where('action', 'integration.native.envelope_updated')->sole();
        $this->assertSame('Synthetic renamed agreement', $updated->payload['title'] ?? null);

        $this->patchJson('/api/v1/envelopes/'.$draft, ['title' => "Line\nbreak"], $this->headers())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');

        $sent = $this->sent();
        $this->patchJson('/api/v1/envelopes/'.$sent->public_id, ['title' => 'Too late'], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_transition');
        $this->assertNotSame('Too late', $sent->refresh()->title);
    }

    public function test_an_envelope_says_where_a_person_opens_it(): void
    {
        $draft = $this->draft();

        $this->getJson('/api/v1/envelopes/'.$draft, $this->headers())
            ->assertOk()
            ->assertJsonPath('console_url', route('agreements.show', ['workspace' => $this->scenario->workspace->public_id, 'envelope' => $draft]));
    }

    // ------------------------------------------------------------------ the sender's fields

    public function test_a_template_version_lists_the_fields_the_sender_may_fill(): void
    {
        $version = $this->scenario->publishedTemplateVersion();

        $fields = $this->getJson('/api/v1/templates/'.$version->template->public_id, $this->headers())
            ->assertOk()
            ->json('versions.0.sender_fields');

        // The read-only agreement date is the sender's alone; the second signer's notes are
        // material and frozen by the first signer's acceptance, so only the sender can fill them.
        // Signatures, signer-specific fields, the first signer's own fields and the
        // service-supplied signing date are never listed.
        $this->assertSame(['agreement_effective_date', 'seller_notes'], array_column($fields, 'id'));
        $this->assertSame(
            ['id' => 'agreement_effective_date', 'label' => null, 'alias' => null, 'type' => 'agreement_date', 'recipient_id' => 'buyer', 'required' => true, 'read_only' => true],
            $fields[0],
        );
    }

    // ------------------------------------------------------------------ a notice letter by upload

    public function test_a_notice_letter_is_named_by_an_upload_and_the_upload_is_used_once(): void
    {
        $contract = $this->importedContract('AA-1');
        $pdf = ImportScenario::pdf('notice-by-upload');
        $upload = $this->uploaded($pdf, 'synthetic-letter.pdf');

        $response = $this->postJson($this->noticesUrl($contract), [
            'kind' => 'notice',
            'effective_date' => '2026-06-20',
            'reason' => 'Synthetic notice sent by letter',
            'document_id' => $upload,
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('instrument.imported_record.sha256', hash('sha256', $pdf))
            ->assertJsonPath('instrument.imported_record.file_name', 'synthetic-letter.pdf')
            ->assertJsonPath('instrument.imported_record.source.system', NoticeRecorder::SOURCE_SYSTEM);

        $this->assertNotNull(ContractImportUpload::query()->where('public_id', $upload)->sole()->consumed_at);

        $this->get('/api/v1/contracts/'.$contract->public_id.'/instruments/'.$response->json('instrument.id').'/document', $this->headers())
            ->assertOk()
            ->assertStreamedContent($pdf);

        $this->postJson($this->noticesUrl($contract), [
            'kind' => 'notice',
            'effective_date' => '2026-06-21',
            'reason' => 'The same upload again',
            'document_id' => $upload,
        ], $this->headers())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    public function test_a_letter_inline_and_by_upload_at_once_is_refused(): void
    {
        $contract = $this->importedContract('AA-2');
        $upload = $this->uploaded(ImportScenario::pdf('both'), 'both.pdf');

        $this->postJson($this->noticesUrl($contract), [
            'kind' => 'notice',
            'effective_date' => '2026-06-20',
            'reason' => 'Synthetic notice',
            'document' => base64_encode(ImportScenario::pdf('both-inline')),
            'document_id' => $upload,
        ], $this->headers())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');

        $this->assertNull(ContractImportUpload::query()->where('public_id', $upload)->sole()->consumed_at);
    }

    // ------------------------------------------------------------------ audit

    public function test_a_credentials_send_and_cancel_are_audited_with_the_credential_as_actor(): void
    {
        $envelope = $this->sent();

        $this->postJson('/api/v1/envelopes/'.$envelope->public_id.'/cancel', ['reason' => 'Synthetic withdrawal'], $this->headers())->assertOk();

        $sent = AuditEvent::query()->where('action', 'integration.native.envelope_sent')->sole();
        $cancelled = AuditEvent::query()->where('action', 'integration.native.envelope_cancelled')->sole();

        foreach ([$sent, $cancelled] as $event) {
            $this->assertSame('integration.native credential '.$this->issued->credential->prefix, $event->actor_label);
            $this->assertSame($envelope->public_id, $event->payload['envelope'] ?? null);
            $this->assertArrayNotHasKey('via', $event->payload);
        }

        $this->assertSame('Synthetic withdrawal', $cancelled->payload['reason'] ?? null);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return NativeApiScenario::headers($this->issued);
    }

    private function draft(): string
    {
        $version = $this->scenario->publishedTemplateVersion();

        return (string) $this->postJson('/api/v1/envelopes', [
            'template_version_id' => $version->public_id,
            'values' => ['agreement_effective_date' => '2026-02-01'],
        ], $this->headers())->assertCreated()->json('id');
    }

    private function sent(): Envelope
    {
        $id = $this->draft();
        $this->postJson('/api/v1/envelopes/'.$id.'/send', [], $this->headers())->assertOk();

        $envelope = Envelope::query()->where('public_id', $id)->sole();

        // The scenario records events instead of mailing; the first invitation is stamped here,
        // as delivery would, so the cooldown has something to count from.
        EnvelopeRecipient::query()
            ->where('envelope_id', $envelope->getKey())
            ->where('state', RecipientState::Active->value)
            ->update(['invited_at' => now()]);

        return $envelope->refresh();
    }

    private function resendUrl(Envelope $envelope, EnvelopeRecipient $recipient): string
    {
        return '/api/v1/envelopes/'.$envelope->public_id.'/recipients/'.$recipient->public_id.'/resend';
    }

    private function invitationsTo(EnvelopeRecipient $recipient): int
    {
        return OutboundMail::query()
            ->where('kind', MailKind::Invitation->value)
            ->where('related_type', $recipient->getMorphClass())
            ->where('related_id', (string) $recipient->getKey())
            ->count();
    }

    private function importedContract(string $sourceId): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId), $this->headers())
            ->assertCreated()
            ->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    private function uploaded(string $pdf, string $fileName): string
    {
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => $fileName, 'file_size' => strlen($pdf)], $this->headers())
            ->assertCreated();

        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

        return (string) $issued->json('document_id');
    }

    private function noticesUrl(Contract $contract): string
    {
        return '/api/v1/contracts/'.$contract->public_id.'/notices';
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\EnvelopeFinalizer;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\VerificationMethod;
use App\Domain\Signing\Models\RecipientAttestation;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FinalizationScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\Support\PdfFixtures;
use Tests\Support\ReadsMailedOtpCodes;
use Tests\Support\SigningScenario;
use Tests\Support\SyntheticImages;
use Tests\TestCase;

/**
 * A recipient who arrives through the compatibility resolver signs on the strength of the code
 * they entered there, and every record of that acceptance names the same code.
 *
 * The resolver used to start its session without citing the challenge it had just verified, so
 * the session, the attestation and the evidence document all said `email_otp` and pointed at
 * nothing. This follows one legacy signer from the code through assent and the published
 * evidence, and requires one challenge id at every step.
 */
class LegacyResolverEvidenceTest extends TestCase
{
    use InteractsWithSigningSession;
    use ReadsMailedOtpCodes;
    use RefreshDatabase;

    public function test_a_legacy_code_is_cited_by_the_session_the_audit_the_attestation_and_the_evidence(): void
    {
        Storage::fake('documents');
        FinalizationScenario::configureSeal();

        $signing = SigningScenario::create(
            revisionBytes: PdfFixtures::bytes(FinalizationScenario::DOCUMENT_FIXTURE),
        )->bind();
        $envelope = $signing->sent();
        $buyer = $signing->recipient($envelope, 'buyer');

        // The resolver: an address, then the code that went to it, from the same browser.
        $this->keepOtpFlow($this->post('/signing/'.$buyer->public_id, ['email' => $buyer->email]))->assertOk();
        $verified = $this->post('/signing/'.$buyer->public_id.'/verify', ['code' => $this->mailedOtpCode()]);
        $verified->assertRedirect(route('signing.session.show', ['envelope' => $envelope->public_id]));

        $challenge = SigningOtpChallenge::query()->whereNotNull('verified_at')->sole();
        $this->assertSame(OtpPurpose::LegacyResolve, $challenge->purpose);

        // The session.
        $session = SigningSession::query()->sole();
        $this->assertSame(SigningVerification::LinkOtp, $session->verification_method);
        $this->assertSame($challenge->public_id, $session->otp_challenge_ref);

        // The audit: the verification and the session it admitted name the same record.
        $this->assertSame(
            $challenge->public_id,
            AuditEvent::query()->where('action', 'signing.otp.verified')->sole()->payload['otp_challenge'] ?? null,
        );
        $this->assertSame(
            $challenge->public_id,
            AuditEvent::query()->where('action', 'signing.session.started')->sole()->payload['otp_challenge'] ?? null,
        );

        // Assent, through the signing page like any other session.
        $cookie = $this->signingCookieValue($verified);
        $saved = $this->asSigner($cookie)->postJson(
            route('signing.session.values', ['envelope' => $envelope->public_id]),
            [
                'values' => ['buyer_ack' => true, 'buyer_signature' => SyntheticImages::pngDataUrl()],
                ...$this->displayedReviewFor($envelope, $cookie),
            ],
        );
        $saved->assertOk();

        $this->asSigner($cookie)->post(route('signing.session.accept', ['envelope' => $envelope->public_id]), [
            'consent_accepted' => '1',
            'intent_confirmed' => '1',
            'consent_version' => $envelope->refresh()->consent_policy_version,
            'reviewed_material_sha256' => (string) $saved->json('reviewed.material_values_sha256'),
            'reviewed_envelope_version' => (int) $saved->json('reviewed.envelope_version'),
            'signature_field_ids' => ['buyer_signature'],
        ])->assertRedirect();

        // The attestation.
        $attestation = RecipientAttestation::query()->where('recipient_id', $buyer->getKey())->sole();
        $this->assertSame(VerificationMethod::EmailOtp, $attestation->verification_method);
        $this->assertSame($challenge->public_id, $attestation->otp_challenge_ref);

        // The other party signs, and the agreement is finalized and published.
        $signing->signAs($envelope->refresh(), $signing->recipient($envelope, 'seller'), 'session-seller');
        $this->assertSame(EnvelopeState::Finalizing, $envelope->refresh()->state);

        $this->app->make(EnvelopeFinalizer::class)->finalize($envelope);
        $this->assertSame(EnvelopeState::Completed, $envelope->refresh()->state);

        // The evidence document, as published.
        $artifact = Artifact::query()
            ->where('envelope_id', $envelope->getKey())
            ->where('kind', ArtifactKind::EvidenceJson)
            ->sole();
        $evidence = json_decode((string) Storage::disk('documents')->get($artifact->path), true, 512, JSON_THROW_ON_ERROR);

        $entry = collect($evidence['attestation_chain'])->firstWhere('recipient', $buyer->public_id);
        $this->assertIsArray($entry);
        $this->assertSame('email_otp', $entry['verification_method']);
        $this->assertSame($challenge->public_id, $entry['otp_challenge']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\EnvelopeFieldValue;
use App\Domain\Signing\Models\RecipientAttestation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\GuestSigningScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\Support\SigningFixtures;
use Tests\Support\SyntheticImages;
use Tests\TestCase;

/**
 * Clearing a value a signer saved earlier: `clear` on the values save.
 *
 * A save carries `values` (field id => value) and, optionally, `clear` (a list of field ids
 * whose stored value is removed). A clear is a change to the agreement like any other: it is
 * checked against the review the page displayed, refused for exactly the fields a value would
 * be refused for (someone else's, read-only, service-supplied, frozen, or after the signer
 * has signed), and it advances the envelope version and, for a material field, the material
 * digest — so another party's page showing the old value is refused as stale. It is also
 * refused for a required field: the box would be empty and the acceptance would refuse it
 * anyway, so the save says so where the signer can act on it. Clearing a field that holds
 * nothing writes nothing and leaves the version alone.
 */
class GuestSigningClearValuesTest extends TestCase
{
    use InteractsWithSigningSession;
    use RefreshDatabase;

    public function test_an_optional_text_and_an_optional_date_are_cleared_and_stay_cleared_on_reload(): void
    {
        $scenario = GuestSigningScenario::sent(['field_schema' => self::schemaWithOptionalDate()]);
        $cookie = $this->startSigningSession($scenario);

        $this->save($scenario, $cookie, [
            'values' => ['buyer_notes' => 'Synthetic note from the buyer.', 'agreement_effective_date' => '2026-04-01'],
            ...$this->displayedReview($scenario, $cookie),
        ])->assertOk();

        $before = $this->signingPagePayload($scenario, $cookie);
        $this->assertSame('Synthetic note from the buyer.', $before['values']['buyer_notes']);
        $this->assertSame('2026-04-01', $before['values']['agreement_effective_date']);

        $cleared = $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes', 'agreement_effective_date'],
            ...self::reviewFrom($before['reviewed']),
        ]);

        $cleared->assertOk();
        $this->assertEqualsCanonicalizing(['buyer_notes', 'agreement_effective_date'], $cleared->json('field_ids'));

        // Both halves of the review move, exactly as they do when a material value changes.
        $this->assertNotSame($before['reviewed']['material_values_sha256'], $cleared->json('reviewed.material_values_sha256'));
        $this->assertSame($before['reviewed']['envelope_version'] + 1, $cleared->json('reviewed.envelope_version'));

        $envelope = $scenario->envelope->refresh();
        $this->assertSame($envelope->version, $cleared->json('reviewed.envelope_version'));
        $this->assertSame(
            app(EnvelopeStateMachine::class)->materialValuesDigest($envelope),
            $cleared->json('reviewed.material_values_sha256'),
        );

        $this->assertDatabaseMissing('envelope_field_values', ['schema_field_id' => 'buyer_notes']);
        $this->assertDatabaseMissing('envelope_field_values', ['schema_field_id' => 'agreement_effective_date']);

        // The reloaded page shows the empty boxes and the review the save returned.
        $after = $this->signingPagePayload($scenario, $cookie);
        $this->assertArrayNotHasKey('buyer_notes', $after['values']);
        $this->assertArrayNotHasKey('agreement_effective_date', $after['values']);
        $this->assertSame($cleared->json('reviewed'), $after['reviewed']);
    }

    public function test_clearing_returns_the_digest_of_an_agreement_that_never_had_the_value(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);
        $untouched = $this->signingPagePayload($scenario, $cookie)['reviewed'];

        $saved = $this->save($scenario, $cookie, [
            'values' => ['buyer_notes' => 'Synthetic note.'],
            ...self::reviewFrom($untouched),
        ]);
        $saved->assertOk();

        $cleared = $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes'],
            ...self::reviewFrom($saved->json('reviewed')),
        ]);
        $cleared->assertOk();

        // "Not filled in" and "filled in, then cleared" are the same fact and have one digest.
        $this->assertSame($untouched['material_values_sha256'], $cleared->json('reviewed.material_values_sha256'));
        $this->assertSame($untouched['envelope_version'] + 2, $cleared->json('reviewed.envelope_version'));
    }

    public function test_clearing_a_field_that_holds_nothing_writes_nothing(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);
        $shown = $this->signingPagePayload($scenario, $cookie)['reviewed'];
        $version = $scenario->envelope->refresh()->version;

        $response = $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes'],
            ...self::reviewFrom($shown),
        ]);

        $response->assertOk();
        // Acknowledged, so the page can drop its unsaved mark, but nothing moved.
        $response->assertJsonPath('field_ids', ['buyer_notes']);
        $this->assertSame($shown, $response->json('reviewed'));
        $this->assertSame($version, $scenario->envelope->refresh()->version);
    }

    public function test_a_required_field_cannot_be_cleared(): void
    {
        $scenario = GuestSigningScenario::sent([
            'field_schema' => SigningFixtures::mutateField(
                SigningFixtures::sequentialTwoSigners(),
                'buyer_notes',
                ['required' => true],
            ),
        ]);
        $cookie = $this->startSigningSession($scenario);

        $saved = $this->save($scenario, $cookie, [
            'values' => ['buyer_notes' => 'Synthetic required note.'],
            ...$this->displayedReview($scenario, $cookie),
        ]);
        $saved->assertOk();
        $version = $scenario->envelope->refresh()->version;

        $response = $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes'],
            ...self::reviewFrom($saved->json('reviewed')),
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('error', 'field_required');
        $this->assertStringContainsString('required', (string) $response->json('message'));
        $response->assertJsonMissingPath('reviewed');

        $this->assertSame(
            'Synthetic required note.',
            EnvelopeFieldValue::query()->where('schema_field_id', 'buyer_notes')->value('value'),
        );
        $this->assertSame($version, $scenario->envelope->refresh()->version);
    }

    public function test_another_recipients_field_cannot_be_cleared(): void
    {
        $scenario = GuestSigningScenario::sent();
        app(EnvelopeStateMachine::class)->setSenderValues($scenario->envelope, ['seller_notes' => 'Sender note.']);
        $cookie = $this->startSigningSession($scenario);

        $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['seller_notes'],
            ...$this->displayedReview($scenario, $cookie),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('clear.0');

        $this->assertDatabaseHas('envelope_field_values', ['schema_field_id' => 'seller_notes']);
    }

    public function test_a_read_only_field_cannot_be_cleared(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);

        $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['agreement_effective_date'],
            ...$this->displayedReview($scenario, $cookie),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('clear.0');

        $this->assertDatabaseHas('envelope_field_values', ['schema_field_id' => 'agreement_effective_date']);
    }

    public function test_a_field_cannot_be_set_and_cleared_in_one_save(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);

        $this->save($scenario, $cookie, [
            'values' => ['buyer_notes' => 'Synthetic note.'],
            'clear' => ['buyer_notes'],
            ...$this->displayedReview($scenario, $cookie),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('clear.0');

        $this->assertDatabaseMissing('envelope_field_values', ['schema_field_id' => 'buyer_notes']);
    }

    public function test_a_frozen_field_cannot_be_cleared(): void
    {
        $scenario = GuestSigningScenario::sent();
        app(EnvelopeStateMachine::class)->setSenderValues($scenario->envelope, ['seller_notes' => 'Sender note.']);

        // The buyer signs, which freezes the agreement's shared text.
        $buyerCookie = $this->startSigningSession($scenario);
        $this->signAsBuyer($scenario, $buyerCookie);

        $this->inAnotherBrowser();
        $seller = $scenario->recipient('seller')->refresh();
        $this->assertSame(RecipientState::Active, $seller->state);
        $sellerCookie = $this->startSigningSession($scenario, $scenario->invite($seller));
        $version = $scenario->envelope->refresh()->version;

        $this->save($scenario, $sellerCookie, [
            'values' => [],
            'clear' => ['seller_notes'],
            ...$this->displayedReview($scenario, $sellerCookie),
        ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'field_frozen');

        $this->assertSame(
            'Sender note.',
            EnvelopeFieldValue::query()->where('schema_field_id', 'seller_notes')->value('value'),
        );
        $this->assertSame($version, $scenario->envelope->refresh()->version);
    }

    public function test_a_signer_who_has_signed_cannot_clear_anything(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);

        $this->save($scenario, $cookie, [
            'values' => ['buyer_notes' => 'Synthetic note.'],
            ...$this->displayedReview($scenario, $cookie),
        ])->assertOk();
        $signedOn = $this->signAsBuyer($scenario, $cookie);

        // The signed page shows a confirmation, not the form; this is a replayed save.
        $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes'],
            ...$signedOn,
        ])->assertStatus(409);

        $this->assertDatabaseHas('envelope_field_values', ['schema_field_id' => 'buyer_notes']);
    }

    public function test_a_signer_signs_after_clearing_an_optional_field(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);

        $saved = $this->save($scenario, $cookie, [
            'values' => [
                'buyer_ack' => true,
                'buyer_signature' => SyntheticImages::pngDataUrl(),
                'buyer_notes' => 'Synthetic note.',
            ],
            ...$this->displayedReview($scenario, $cookie),
        ]);
        $saved->assertOk();

        $cleared = $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes'],
            ...self::reviewFrom($saved->json('reviewed')),
        ]);
        $cleared->assertOk();
        $this->assertNotSame($saved->json('reviewed.material_values_sha256'), $cleared->json('reviewed.material_values_sha256'));
        $this->assertDatabaseMissing('envelope_field_values', ['schema_field_id' => 'buyer_notes']);

        $this->accept($scenario, $cookie, self::reviewFrom($cleared->json('reviewed')))
            ->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));

        $attestation = RecipientAttestation::query()->sole();
        $this->assertSame($cleared->json('reviewed.material_values_sha256'), $attestation->material_values_sha256);
        $this->assertSame(RecipientState::Signed, $scenario->recipient()->refresh()->state);
    }

    public function test_signing_is_refused_while_a_required_field_is_empty(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);

        // The required acknowledgement is never ticked; the optional note is saved and cleared.
        $saved = $this->save($scenario, $cookie, [
            'values' => ['buyer_signature' => SyntheticImages::pngDataUrl(), 'buyer_notes' => 'Synthetic note.'],
            ...$this->displayedReview($scenario, $cookie),
        ]);
        $cleared = $this->save($scenario, $cookie, [
            'values' => [],
            'clear' => ['buyer_notes'],
            ...self::reviewFrom($saved->json('reviewed')),
        ]);
        $cleared->assertOk();

        $this->accept($scenario, $cookie, self::reviewFrom($cleared->json('reviewed')))
            ->assertSessionHasErrors('signature_field_ids');

        $this->assertSame(0, RecipientAttestation::query()->count());
    }

    /**
     * Parallel signing: a clear by one party is a change the other party's page has not shown.
     */
    public function test_a_clear_makes_another_partys_displayed_review_stale(): void
    {
        $scenario = GuestSigningScenario::sent(['field_schema' => SigningFixtures::parallelTwoSigners()]);
        $alice = $scenario->recipient('alice');
        $bob = $scenario->recipient('bob');

        $aliceCookie = $this->startSigningSession($scenario, $scenario->invite($alice));
        $this->save($scenario, $aliceCookie, [
            'values' => ['shared_term' => 'Synthetic shared term.'],
            ...$this->displayedReview($scenario, $aliceCookie),
        ])->assertOk();

        $this->inAnotherBrowser();
        $bobCookie = $this->startSigningSession($scenario, $scenario->invite($bob));
        $bobPage = $this->signingPagePayload($scenario, $bobCookie);
        $this->assertSame('Synthetic shared term.', $bobPage['values']['shared_term']);

        $this->inAnotherBrowser();
        $this->save($scenario, $aliceCookie, [
            'values' => [],
            'clear' => ['shared_term'],
            ...$this->displayedReview($scenario, $aliceCookie),
        ])->assertOk();

        // Bob's page still shows the term, so his save is refused and he reloads.
        $this->inAnotherBrowser();
        $this->save($scenario, $bobCookie, [
            'values' => ['bob_signature' => SyntheticImages::pngDataUrl()],
            ...self::reviewFrom($bobPage['reviewed']),
        ])
            ->assertStatus(409)
            ->assertJsonPath('error', 'stale_review')
            ->assertJsonPath('reason', 'material_values_moved');

        $this->assertArrayNotHasKey('shared_term', $this->signingPagePayload($scenario, $bobCookie)['values']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function schemaWithOptionalDate(): array
    {
        // The agreement date, made something the buyer fills in and may leave blank.
        return SigningFixtures::mutateField(
            SigningFixtures::sequentialTwoSigners(),
            'agreement_effective_date',
            ['required' => false, 'read_only' => false],
        );
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function save(GuestSigningScenario $scenario, string $cookie, array $body): TestResponse
    {
        return $this->asSigner($cookie)
            ->postJson(GuestSigningScenario::sessionUrl($scenario->envelope, '/values'), $body);
    }

    /**
     * @return array{reviewed_material_sha256: string, reviewed_envelope_version: int} The review signed.
     */
    private function signAsBuyer(GuestSigningScenario $scenario, string $cookie): array
    {
        $saved = $this->save($scenario, $cookie, [
            'values' => ['buyer_ack' => true, 'buyer_signature' => SyntheticImages::pngDataUrl()],
            ...$this->displayedReview($scenario, $cookie),
        ]);
        $saved->assertOk();

        $reviewed = self::reviewFrom($saved->json('reviewed'));
        $this->accept($scenario, $cookie, $reviewed)
            ->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));

        return $reviewed;
    }

    /**
     * @param  array{reviewed_material_sha256: string, reviewed_envelope_version: int}  $reviewed
     */
    private function accept(GuestSigningScenario $scenario, string $cookie, array $reviewed): TestResponse
    {
        return $this->asSigner($cookie)->post(GuestSigningScenario::sessionUrl($scenario->envelope, '/accept'), [
            'consent_accepted' => '1',
            'intent_confirmed' => '1',
            'consent_version' => $scenario->envelope->refresh()->consent_policy_version,
            ...$reviewed,
            'signature_field_ids' => ['buyer_signature'],
        ]);
    }
}

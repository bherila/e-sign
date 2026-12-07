<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Delivery\Webhooks\TextRedactor;
use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Contracts\PdfSealer;
use App\Domain\Evidence\Contracts\SealIdentity;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\CompletionReportDocument;
use App\Domain\Evidence\Finalization\EnvelopeFinalizer;
use App\Domain\Evidence\Finalization\ExecutedDocumentRenderer;
use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Preparation\Contracts\PdfAssembler;
use App\Domain\Preparation\Documents\DocumentBlobStore;
use App\Domain\Signing\Contracts\AnchorResolution;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Support\Facades\Storage;

/**
 * An envelope that has actually been signed by two people and is sitting in `finalizing`,
 * with real document bytes behind it and the fixture seal material configured.
 *
 * Everything is synthetic (AGENTS.md): the document is the committed
 * `multi-page-mixed-size` fixture, the parties are `SigningFixtures`' example buyer and
 * seller, and the key material is the generated fixture key that signs nothing real.
 *
 * The point of building it through the real state machine rather than by inserting rows is
 * that the finalization suite is about what happens *after* two genuine acceptances — the
 * attestations, their chained digests, and the frozen values all have to be the ones the
 * signing rules actually produced, or the evidence being tested is evidence of nothing.
 */
final class FinalizationScenario
{
    /** Three pages, three different sizes: enough for both signers' fields plus a spare. */
    public const DOCUMENT_FIXTURE = 'multi-page-mixed-size';

    public readonly SigningScenario $signing;

    public readonly Envelope $envelope;

    /**
     * @param  array<string, mixed>|null  $fieldSchema  Another schema, and the recipients who
     *                                                  sign it in order; null for the buyer and seller.
     * @param  list<string>  $signers
     * @param  (\Closure(Envelope, SigningScenario): void)|null  $beforeSend  Runs against the prepared
     *                                                                        draft, before it is sent.
     * @param  (\Closure(Envelope, SigningScenario, string): void)|null  $afterSign  Runs after each acceptance,
     *                                                                               before the next one.
     */
    private function __construct(
        AssuranceLevel $level,
        bool $reset,
        ?array $fieldSchema = null,
        array $signers = ['buyer', 'seller'],
        ?\Closure $beforeSend = null,
        ?\Closure $afterSign = null,
    ) {
        // `Storage::fake()` *clears* the disk, and `configureSeal()` puts the active key back
        // to fixture key A. Both are what a single-scenario test wants and both are wrong for
        // the second envelope of the rotation drill, which has to keep the first envelope's
        // artifacts on disk and must be sealed under whatever key the test has rotated to.
        if ($reset) {
            Storage::fake('documents');

            self::configureSeal();
        }

        $this->signing = SigningScenario::create(
            revisionBytes: PdfFixtures::bytes(self::DOCUMENT_FIXTURE),
        )->bind();

        $envelope = $this->signing->preparedDraft(array_filter([
            'assurance_level' => $level->value,
            'field_schema' => $fieldSchema,
        ], static fn (mixed $value): bool => $value !== null));

        if ($beforeSend !== null) {
            $beforeSend($envelope, $this->signing);
        }

        $this->signing->machine()->send($envelope->refresh());

        foreach ($signers as $signer) {
            $this->signing->signAs($envelope->refresh(), $this->signing->recipient($envelope, $signer), 'session-'.$signer);

            if ($afterSign !== null) {
                $afterSign($envelope->refresh(), $this->signing, $signer);
            }
        }

        $this->envelope = $envelope->refresh();

        if ($this->envelope->state !== EnvelopeState::Finalizing) {
            throw new \RuntimeException(
                'The scenario did not reach finalizing; it is in '.$this->envelope->state->value.'.',
            );
        }
    }

    /**
     * @param  bool  $reset  Re-fake the documents disk and reset the seal configuration.
     *                       Pass false for a second scenario in the same test, which needs the
     *                       first one's artifacts to survive and the current seal key to stand.
     */
    public static function signed(AssuranceLevel $level = AssuranceLevel::PadesBB, bool $reset = true): self
    {
        return new self($level, $reset);
    }

    /**
     * The same, for another field schema, accepted by `$actors` in that order.
     *
     * `$beforeSend` reshapes the draft first: an upgrade test puts rows back the way an earlier
     * release wrote them and proves the current code sends and completes them correctly.
     *
     * @param  array<string, mixed>  $fieldSchema
     * @param  list<string>  $actors
     * @param  (\Closure(Envelope, SigningScenario): void)|null  $beforeSend
     */
    public static function signedWith(array $fieldSchema, array $actors, ?\Closure $beforeSend = null): self
    {
        return new self(AssuranceLevel::PadesBB, true, $fieldSchema, $actors, $beforeSend);
    }

    /**
     * The default buyer-and-seller scenario, with `$afterSign` run after each acceptance and
     * before the next. An upgrade test rewrites the acceptance just made the way an earlier
     * release wrote it, so the next one chains onto a row of the old shape.
     *
     * @param  \Closure(Envelope, SigningScenario, string): void  $afterSign
     */
    public static function signedWithAfterEach(\Closure $afterSign): self
    {
        return new self(AssuranceLevel::PadesBB, true, afterSign: $afterSign);
    }

    /**
     * Point the seal configuration at the generated fixture key material.
     *
     * No TSA: the default scenario seals at B-B, and a test that wants B-T sets the URL
     * itself so the "requested B-T with no authority" case stays explicit.
     */
    public static function configureSeal(): void
    {
        config([
            'esign.seal.key_id' => SealingFixtures::KEY_ID,
            'esign.seal.certificate_path' => base_path('tests/Fixtures/crypto/seal.test.crt'),
            'esign.seal.private_key_path' => base_path('tests/Fixtures/crypto/seal.test.pkey'),
            'esign.seal.chain_path' => base_path('tests/Fixtures/crypto/root.test.crt'),
            'esign.seal.digest_algorithm' => 'sha256',
            'esign.tsa.url' => '',
        ]);
    }

    /**
     * A finalizer wired from the container, with individual collaborators swapped out.
     *
     * Resolving the rest through the container keeps the service provider's wiring on the
     * tested path, which matters: a test that hand-built every dependency would pass even if
     * the application wired the finalizer to nothing.
     */
    public function finalizer(
        ?ArtifactStore $store = null,
        ?PdfSealer $sealer = null,
        ?ExecutedDocumentRenderer $renderer = null,
        ?EnvelopeEventSink $sink = null,
    ): EnvelopeFinalizer {
        return new EnvelopeFinalizer(
            stateMachine: $sink === null
                ? app(EnvelopeStateMachine::class)
                : new EnvelopeStateMachine($sink, $this->signing->assurance, app(AnchorResolution::class)),
            sealer: $sealer ?? app(PdfSealer::class),
            validator: app(ArtifactValidator::class),
            sealIdentity: app(SealIdentity::class),
            renderer: $renderer ?? new ExecutedDocumentRenderer(app(PdfAssembler::class)),
            completionReport: app(CompletionReportDocument::class),
            store: $store ?? app(ArtifactStore::class),
            documents: app(DocumentBlobStore::class),
            redactor: app(TextRedactor::class),
            disk: 'documents',
        );
    }

    public function machine(): EnvelopeStateMachine
    {
        return $this->signing->machine();
    }
}

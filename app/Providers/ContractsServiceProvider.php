<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Contracts\Console\BackfillContractsCommand;
use App\Domain\Contracts\Console\ContractHoldCommand;
use App\Domain\Contracts\Console\PruneUnusedUploadsCommand;
use App\Domain\Contracts\Console\PurgeImportedDocumentsCommand;
use App\Domain\Contracts\Console\RefreshContractStatusCommand;
use App\Domain\Contracts\ContractRecordingTrigger;
use App\Domain\Contracts\Privacy\ContractCounterpartyEraser;
use App\Domain\Contracts\Retention\ContractRetentionAnchors;
use App\Domain\Contracts\Retention\ImportedDocumentsForVerification;
use App\Domain\Delivery\Events\CompositeEnvelopeEventSink;
use App\Domain\Evidence\Contracts\RecipientContactCopies;
use App\Domain\Evidence\Contracts\RetentionAnchors;
use App\Domain\Evidence\Contracts\VerifiableDocuments;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the Contracts module (docs/contracts/README.md).
 *
 * Four seams, all in the direction the module rules require — Contracts depends on Signing and
 * Evidence, and neither of them learns that contracts exist:
 *
 * - **Retention.** Evidence asks `RetentionAnchors` whether something an envelope belongs to
 *   keeps it or holds it. This is the only binding of that port, deliberately: Evidence has no
 *   default, so a sweep that cannot ask fails to resolve instead of deleting a contract's
 *   documents.
 * - **Privacy erasure.** Evidence's `RecipientEraser` asks `RecipientContactCopies` to rewrite
 *   any copy of an erased person's details; {@see ContractCounterpartyEraser} rewrites the
 *   contract counterparties copied from that envelope. Also bound only here, for the same reason.
 * - **Integrity verification.** `esign:artifacts:verify` asks `VerifiableDocuments` for documents
 *   kept outside the `artifacts` table; {@see ImportedDocumentsForVerification} lists the imported
 *   ones. Bound only here too: a verifier that could not ask must not report the corpus intact.
 * - **Completion.** {@see ContractRecordingTrigger} joins the envelope event composite with
 *   `extend()`, after the audit sink, the webhook outbox, and the finalization trigger, the same
 *   way the Evidence module adds its trigger. It writes nothing inside the transition's
 *   transaction and queues its job after the commit.
 *
 * Registered last in bootstrap/providers.php so its `boot()` extends whatever the Delivery and
 * Evidence providers composed.
 */
final class ContractsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RetentionAnchors::class, ContractRetentionAnchors::class);
        $this->app->bind(RecipientContactCopies::class, ContractCounterpartyEraser::class);
        $this->app->bind(VerifiableDocuments::class, ImportedDocumentsForVerification::class);
    }

    public function boot(): void
    {
        $this->app->extend(
            EnvelopeEventSink::class,
            static function (EnvelopeEventSink $sink, Application $app): EnvelopeEventSink {
                $sinks = $sink instanceof CompositeEnvelopeEventSink ? $sink->sinks() : [$sink];
                $sinks[] = $app->make(ContractRecordingTrigger::class);

                return new CompositeEnvelopeEventSink(...$sinks);
            },
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                BackfillContractsCommand::class,
                ContractHoldCommand::class,
                PruneUnusedUploadsCommand::class,
                PurgeImportedDocumentsCommand::class,
                RefreshContractStatusCommand::class,
            ]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Contracts;

use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\VerifiableDocument;
use Carbon\CarbonImmutable;

/**
 * Documents a module above Evidence keeps through the same `ArtifactStore`, outside the
 * `artifacts` table, that integrity verification must re-read as well.
 *
 * {@see ArtifactIntegrityVerifier} walks `artifacts`, which belongs to envelopes. The Contracts
 * module stores the executed PDFs it imports (and the letters of recorded notices) byte for byte
 * under a root of its own, with its own digest, and Evidence must not import it; so the verifier
 * asks through this port for what to check and checks it the same way.
 *
 * There is deliberately **no default binding**, for the same reason as {@see RetentionAnchors}:
 * a verifier that could not ask would report a corpus as intact without having read part of it,
 * so an unbound port fails when the verifier is resolved instead.
 */
interface VerifiableDocuments
{
    /**
     * Every document whose bytes are meant to be retained now, in a stable order. One whose bytes
     * were removed on purpose (by retention) is not listed: reporting it as missing would make a
     * correctly applied retention policy look like data loss.
     *
     * @param  string|null  $workspacePublicId  Only documents of this workspace, by public id.
     * @param  CarbonImmutable|null  $since  Only documents stored at or after this moment.
     * @return iterable<VerifiableDocument>
     */
    public function forVerification(?string $workspacePublicId, ?CarbonImmutable $since): iterable;
}

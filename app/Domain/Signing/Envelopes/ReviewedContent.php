<?php

declare(strict_types=1);

namespace App\Domain\Signing\Envelopes;

/**
 * What a signing page displayed: the envelope version and the material digest it rendered.
 *
 * The same two values an {@see AcceptanceRequest} quotes back, stated earlier. A values save
 * carries them so that the state machine can compare them with the locked envelope *before*
 * it writes anything and before it hands back a fresh review. Without them a save made from a
 * page still showing superseded terms would succeed and return the current digest, and the
 * page would adopt a review of text it never displayed (docs/ARCHITECTURE.md invariant 2).
 *
 * Like the acceptance's pair, these arrive from the caller and are never read inside:
 * substituting the envelope's current values would satisfy the check and defeat it.
 */
final readonly class ReviewedContent
{
    public function __construct(
        public string $materialValuesSha256,
        public int $envelopeVersion,
    ) {}
}

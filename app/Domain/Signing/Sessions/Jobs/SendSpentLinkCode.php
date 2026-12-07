<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions\Jobs;

use App\Domain\Signing\Sessions\SpentLinkReverification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The half of "Send me a code" that decides whether a code goes out.
 *
 * Dispatched by every press of the button on a refused invitation link, whatever the token
 * was, so the request that answers the press does the same work for an unknown token as for a
 * spent one: it queues this and renders the neutral page. Whether the token is a spent link
 * that may still re-verify, and the writes and the mail that follow when it is, happen here,
 * after the response has gone ({@see SpentLinkReverification::send()}).
 *
 * Carries verifiers, never credentials: the SHA-256 of the invitation token (the value
 * `recipient_invitations.token_hash` already holds), the keyed digest of the browser's
 * `esign_otp_flow` cookie (the value the challenge will hold), and the keyed digest of the
 * client address.
 *
 * One try. A code that failed to go out is asked for again by pressing the button again; a
 * retry an hour later would mail a code nobody is waiting for.
 */
final class SendSpentLinkCode implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $envelopeId,
        public readonly string $tokenHash,
        public readonly string $flowHash,
        public readonly string $ipHash,
    ) {}

    public function handle(SpentLinkReverification $reverification): void
    {
        $reverification->send($this->envelopeId, $this->tokenHash, $this->flowHash, $this->ipHash);
    }
}

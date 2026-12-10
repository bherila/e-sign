<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use SensitiveParameter;

/**
 * One authentication attempt that a one-time code belongs to: a browser, and for a session
 * start, the invitation link it is following.
 *
 * A code proves that somebody read a mailbox. On its own it says nothing about *which* request
 * it was read for, so a verification recorded against a recipient used to count for every
 * browser and every later link of that recipient until it aged out. This is what a challenge is
 * now bound to instead, and {@see OtpChallenges} answers only to the same flow that asked:
 *
 * - `token` is the random value in the `esign_otp_flow` cookie ({@see OtpFlowCookie}). Only its
 *   keyed digest is stored. A second browser has a different one, or none.
 * - `invitationId` is the invitation a session-start code was asked for from, so a newly issued
 *   link — even one opened in the same browser — starts a new attempt. The compatibility
 *   resolver has no invitation until the code is right, and passes null.
 *
 * Retries of the same attempt keep both, which is what lets a resubmitted form or a second
 * click of Continue rely on the code that was already entered.
 */
final readonly class OtpFlow
{
    public function __construct(
        #[SensitiveParameter] private string $token,
        public ?int $invitationId,
    ) {}

    /**
     * The same browser, following a particular invitation link.
     *
     * For a caller that learns which invitation the attempt is about only after it has read
     * the cookie: the spent-link flow looks the link up from the token in its URL.
     */
    public function forInvitation(?int $invitationId): self
    {
        return new self($this->token, $invitationId);
    }

    /** The digest a challenge stores. Never the token itself. */
    public function bindingHash(KeyedDigest $digest): string
    {
        return $digest->of('signing.otp.flow', $this->token);
    }

    /** The value the cookie carries. Only {@see OtpFlowCookie} has a reason to read it. */
    public function token(): string
    {
        return $this->token;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Events\Exceptions;

use RuntimeException;

/**
 * A sender asked to resend a signing invitation and it was not done.
 *
 * Three reasons, each a stable token the sender's page and the native error body carry:
 *
 * - `not_open`: the agreement is no longer out for signature (completed, cancelled, declined,
 *   expired, or still a draft). An invitation to sign something that cannot be signed is worse
 *   than none.
 * - `not_waiting`: this recipient is not the one being waited on — they have signed or declined,
 *   their stage has not been reached yet, they only receive a copy, or they were never invited.
 *   Writing to a later signer early would disclose the agreement before the sender's order
 *   reached them.
 * - `too_soon`: an invitation or reminder went to this recipient moments ago. `retryAfterSeconds`
 *   says when another may go; a button pressed twice must not mail somebody twice.
 */
final class InvitationResendRefused extends RuntimeException
{
    public const NOT_OPEN = 'not_open';

    public const NOT_WAITING = 'not_waiting';

    public const TOO_SOON = 'too_soon';

    private function __construct(string $message, public readonly string $reason, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    public static function notOpen(): self
    {
        return new self('This agreement is no longer out for signature, so there is no invitation to send.', self::NOT_OPEN);
    }

    public static function notWaiting(): self
    {
        return new self('This recipient is not the one being waited on, so there is no invitation to resend to them now.', self::NOT_WAITING);
    }

    public static function tooSoon(int $retryAfterSeconds): self
    {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        return new self(
            'An invitation or reminder went to this recipient moments ago. Try again in '.$minutes.' minute'.($minutes === 1 ? '' : 's').'.',
            self::TOO_SOON,
            $retryAfterSeconds,
        );
    }
}

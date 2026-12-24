<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail;

/**
 * Something mail is sent about, that knows whether it may still be sent. For what lives in a
 * module Delivery does not depend on; {@see QueuedMailCheck} asks it before each attempt.
 */
interface ChecksQueuedMail
{
    /** Why mail about this must not go to the address any more (a {@see QueuedMailCheck} constant), or null when it may. */
    public function reasonToWithdrawMailTo(string $address): ?string;
}

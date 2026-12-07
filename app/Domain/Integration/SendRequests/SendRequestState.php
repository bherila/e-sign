<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests;

/**
 * Where an agent's request to send a draft stands (issue #252).
 *
 * `pending` until exactly one of the others settles it, and then never again: every other state
 * is final. `approved` means a person approved it and the envelope was sent, as them, through the
 * ordinary send. `declined` carries the person's optional reason. `expired` is the request's own
 * clock running out, not the envelope's. `invalidated` means what was asked for no longer exists:
 * the draft was edited, sent or cancelled some other way ({@see SendRequest::$invalidated_reason}).
 */
enum SendRequestState: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
    case Expired = 'expired';
    case Invalidated = 'invalidated';

    public function isPending(): bool
    {
        return $this === self::Pending;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $state): string => $state->value, self::cases());
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Status;

use App\Domain\Contracts\Terms\DerivedStatus;

/**
 * What one refresh of one contract did.
 */
final readonly class RefreshOutcome
{
    /**
     * @param  list<string>  $published  Webhook event names published by this refresh.
     */
    public function __construct(
        public string $previousStatus,
        public DerivedStatus $derived,
        public bool $changed,
        public array $published,
    ) {}

    public function statusChanged(): bool
    {
        return $this->previousStatus !== $this->derived->status->value;
    }
}

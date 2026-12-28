<?php

declare(strict_types=1);

namespace App\Domain\Identity\Audit;

use App\Domain\Identity\Models\IdentityBinding;
use BWH\Auth\OAuth\Lifecycle\IdentityRebound;

/**
 * Records that a binding moved to the subject its person signs in with after a merge at the
 * identity provider. Synchronous, so it commits or rolls back with the move.
 */
final readonly class RecordIdentityRebound
{
    public function __construct(private AuditRecorder $audit) {}

    public function handle(IdentityRebound $event): void
    {
        if (! $event->account instanceof IdentityBinding) {
            return;
        }

        $this->audit->record(AuditActor::system('identity provider merge'), 'identity.binding_moved', $event->account->user, [
            'issuer' => $event->provider,
            'former_subject' => $event->formerSubject,
            'subject' => $event->subject,
        ]);
    }
}

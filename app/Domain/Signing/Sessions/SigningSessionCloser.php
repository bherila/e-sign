<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Sessions\Models\SigningSession;
use Carbon\CarbonImmutable;

final readonly class SigningSessionCloser
{
    public function __construct(private AuditRecorder $audit) {}

    public function end(SigningSession $session, string $reason): void
    {
        $now = CarbonImmutable::now();

        SigningSession::query()
            ->whereKey($session->getKey())
            ->whereNull('ended_at')
            ->update(['ended_at' => $now, 'ended_reason' => mb_substr($reason, 0, 32), 'updated_at' => $now]);

        $session->forceFill(['ended_at' => $now, 'ended_reason' => $reason]);

        $this->audit->record(
            AuditActor::system('signing.sessions'),
            'signing.session.ended',
            $session,
            ['reason' => $reason],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Identity\Audit;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use Illuminate\Database\Eloquent\Model;

/**
 * The only supported way to write an audit event.
 *
 * Going through a recorder keeps action names and actor shapes consistent and gives the
 * Evidence module one place to hook when it takes over the wider trail.
 *
 * An event written while an {@see AuditChannel} is set carries it as `via` in its payload (an
 * agent's MCP tool call is `via: mcp`). An event written while an agent holding a person's OAuth
 * token is the request's principal (issue #242) carries the client that acted as
 * `oauth_client: {id, name}`; the actor is the person. Nothing else changes: an event written any
 * other way has exactly the payload it always had.
 */
class AuditRecorder
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(AuditActor $actor, string $action, ?Model $subject = null, array $payload = []): AuditEvent
    {
        $via = app(AuditChannel::class)->current();

        if ($via !== null) {
            $payload['via'] = $via;
        }

        $grant = app(CurrentPrincipal::class)->agentGrant();

        if ($grant !== null) {
            $payload['oauth_client'] = $grant->clientForAudit();
        }

        return AuditEvent::create([
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'actor_label' => $actor->label,
            'action' => $action,
            'subject_type' => $subject === null ? null : $subject::class,
            'subject_id' => $subject === null ? null : (string) $subject->getKey(),
            'payload' => $payload === [] ? null : $payload,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests;

use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailOutbox;
use App\Domain\Delivery\Mail\MailRecipient;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Models\User;

/**
 * Tells the people who may decide a send request that one is waiting (issue #252).
 *
 * The people are the ones {@see SendRequests::maySee()} names: the person the agent acts for, and
 * the workspace's owners and administrators. Each gets one email through the outbox, exactly as
 * every other message this application sends ({@see MailOutbox}: the row and the job are written
 * with the request, and the job runs after it commits, so a request that rolls back mails nobody).
 * The in-app half is the agreements list's alert and the agreement page's panel, which read the
 * pending requests directly, as the list's undelivered-invitation alert does; nothing extra is
 * stored for it.
 */
final readonly class SendRequestNotifier
{
    public function __construct(private MailOutbox $outbox) {}

    /**
     * @return list<User> Who was emailed.
     */
    public function requested(SendRequest $request): array
    {
        $request->loadMissing(['envelope.workspace', 'requestedBy']);
        $envelope = $request->envelope;
        $workspace = $envelope->workspace;
        $url = route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id]);
        $told = [];

        foreach ($this->audience($request) as $person) {
            $this->outbox->enqueue(
                kind: MailKind::SendRequest,
                recipient: new MailRecipient((string) $person->email, is_string($person->name) ? $person->name : null),
                context: new MailContext(
                    recipientName: is_string($person->name) && trim($person->name) !== '' ? $person->name : MailContext::UNNAMED_RECIPIENT,
                    senderName: $workspace->name,
                    agreementTitle: $envelope->title,
                    actionUrl: $url,
                    expiresAt: $request->expires_at,
                    actorName: $request->requesterLabel(),
                ),
                workspace: $workspace,
                related: $request,
            );

            $told[] = $person;
        }

        return $told;
    }

    /**
     * The person the agent acts for, then the owners and administrators, each once, and only
     * those with an address to write to.
     *
     * @return list<User>
     */
    private function audience(SendRequest $request): array
    {
        $people = [];

        if ($request->requestedBy instanceof User) {
            $people[$request->requestedBy->getKey()] = $request->requestedBy;
        }

        $deciders = WorkspaceMembership::query()
            ->where('workspace_id', $request->workspace_id)
            ->whereIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
            ->orderBy('id')
            ->with('user')
            ->get();

        foreach ($deciders as $membership) {
            $user = $membership->user;

            if ($user instanceof User) {
                $people[$user->getKey()] ??= $user;
            }
        }

        return array_values(array_filter(
            $people,
            static fn (User $person): bool => is_string($person->email) && filter_var(trim($person->email), FILTER_VALIDATE_EMAIL) !== false,
        ));
    }
}

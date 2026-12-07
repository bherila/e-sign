<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * To a person who may decide it: an agent asked to send a draft (issue #252).
 *
 * Goes to the person the agent acts for and to the workspace's owners and administrators
 * (App\Domain\Integration\SendRequests\SendRequestNotifier). `$context->actorName` says who asked
 * (a person's agent and its client, or a service credential), `$context->expiresAt` when the
 * request lapses. The one link is the agreement's page in the app (`$context->actionUrl`), behind
 * sign-in: it is where the request is read in full and approved or declined, and it grants nothing
 * by itself. Nothing is sent by reading the message or opening the link.
 */
class SendRequestMail extends OutboundMailable
{
    protected function requiredFields(): array
    {
        return ['recipientName', 'agreementTitle', 'actorName', 'actionUrl'];
    }

    public function subjectLine(): string
    {
        return sprintf('%s asked to send "%s"', $this->subjectPart($this->context->actorName), $this->title());
    }

    protected function markdownView(): string
    {
        return 'mail.send-request';
    }
}

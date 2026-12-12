<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Requests\Mail\MailWebhookBodyLimit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class MailWebhookBodyLimitTest extends TestCase
{
    public function test_mail_feedback_is_bounded_before_capture_and_remains_readable(): void
    {
        $body = str_repeat('a', MailWebhookBodyLimit::MAX_BYTES);
        foreach (['/webhooks/mail/ses', '/webhooks/mail/brevo/', '/webhooks/mail/%62revo'] as $path) {
            $request = Request::create($path, 'POST', content: $body);
            self::assertFalse(MailWebhookBodyLimit::exceeded($request));
            self::assertSame($body, $request->getContent());
            $request->headers->set('Content-Length', (string) (strlen($body) + 1));
            self::assertTrue(MailWebhookBodyLimit::exceeded($request));

            $request = Request::create($path, 'POST', content: $body.'b');
            $request->headers->remove('Content-Length');
            self::assertTrue(MailWebhookBodyLimit::exceeded($request));
            $request->headers->set('Content-Length', '1');
            self::assertTrue(MailWebhookBodyLimit::exceeded($request));
        }
        self::assertFalse(MailWebhookBodyLimit::exceeded(Request::create('/documents', 'POST', content: $body.'b')));
    }
}

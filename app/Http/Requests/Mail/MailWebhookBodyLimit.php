<?php

declare(strict_types=1);

namespace App\Http\Requests\Mail;

use Symfony\Component\HttpFoundation\Request;

/** Run before Laravel materializes a JSON request, including on hosts without the image proxy. */
final class MailWebhookBodyLimit
{
    public const int MAX_BYTES = 524_288;

    public static function exceeded(Request $request): bool
    {
        $path = trim(rawurldecode($request->getPathInfo()), '/');
        if (! in_array($path, ['webhooks/mail/brevo', 'webhooks/mail/ses'], true)) {
            return false;
        }

        if ((int) $request->headers->get('Content-Length') > self::MAX_BYTES) {
            return true;
        }

        // Also measure requests without a declared length. Symfony reopens php://input
        // for the normal capture, so the verifier still receives the original bytes.
        $stream = $request->getContent(true);
        if (! is_resource($stream)) {
            return true;
        }

        $body = stream_get_contents($stream, self::MAX_BYTES + 1);

        return $body === false || strlen($body) > self::MAX_BYTES;
    }
}

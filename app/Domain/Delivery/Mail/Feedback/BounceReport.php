<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail\Feedback;

/**
 * What a provider said about one bounce, reduced to what a sender can act on.
 *
 * Every provider reports a bounce differently; this is the one shape the rest of the
 * application sees, and the shape `signing_request.recipient.email_bounced` carries
 * (docs/delivery/envelope-events.md).
 *
 * - **`type`** is `hard` (the address will not accept mail: fix it) or `soft` (it could not
 *   accept this one: a full mailbox, a greylist, a size limit). Upstream's vocabulary, and the
 *   distinction a sender actually needs.
 * - **`subType`** and **`message`** are the provider's own words. They are third-party plain
 *   text: whatever a receiving mail server chose to say, relayed verbatim apart from the
 *   cleaning below. Never render either as HTML.
 *
 * Cleaning (upstream's v1.43.0 rule, adopted as-is): control, format, line-separator,
 * paragraph-separator and surrogate code points are removed, whitespace is trimmed, an empty
 * result is null, and the result is cut to 500 code points for the message and 64 for the
 * sub-type. A diagnostic line is routinely full of `\r\n`, tabs and the odd zero-width
 * character, and a receiver writing it into a log or a table should not have to clean it again.
 */
final readonly class BounceReport
{
    public const HARD = 'hard';

    public const SOFT = 'soft';

    public const MESSAGE_LIMIT = 500;

    public const SUB_TYPE_LIMIT = 64;

    public ?string $subType;

    public ?string $message;

    /** The cleaned provider text before the length limit: what redactedWith() works on. */
    private ?string $fullSubType;

    private ?string $fullMessage;

    public function __construct(
        public string $type,
        ?string $subType = null,
        ?string $message = null,
    ) {
        $this->fullSubType = self::normalize($subType);
        $this->fullMessage = self::normalize($message);
        $this->subType = self::limit($this->fullSubType, self::SUB_TYPE_LIMIT);
        $this->message = self::limit($this->fullMessage, self::MESSAGE_LIMIT);
    }

    /**
     * The same report with its provider text passed through `$redact`.
     *
     * The redaction sees the whole text, not the cut one: an address or a credential that
     * crosses the length limit would otherwise be cut to a fragment no redaction pattern
     * recognises, and the fragment would survive into the stored report and the webhook.
     *
     * @param  callable(string): string  $redact
     */
    public function redactedWith(callable $redact): self
    {
        return new self(
            $this->type,
            $this->fullSubType === null ? null : $redact($this->fullSubType),
            $this->fullMessage === null ? null : $redact($this->fullMessage),
        );
    }

    public static function hard(?string $subType = null, ?string $message = null): self
    {
        return new self(self::HARD, $subType, $message);
    }

    public static function soft(?string $subType = null, ?string $message = null): self
    {
        return new self(self::SOFT, $subType, $message);
    }

    public function isHard(): bool
    {
        return $this->type === self::HARD;
    }

    /**
     * Stored alongside the provider payload on the mail's event row, and read back from there
     * when anything later needs the classification (the sender's agreement page among them).
     *
     * @return array{type: string, sub_type: string|null, message: string|null}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'sub_type' => $this->subType,
            'message' => $this->message,
        ];
    }

    /**
     * The inverse of toArray(), for a row written by it. Anything else is null rather than a
     * guess: an event row without a classification is a bounce this application cannot
     * describe, not a hard one.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! in_array($value['type'] ?? null, [self::HARD, self::SOFT], true)) {
            return null;
        }

        return new self(
            $value['type'],
            is_string($value['sub_type'] ?? null) ? $value['sub_type'] : null,
            is_string($value['message'] ?? null) ? $value['message'] : null,
        );
    }

    public static function clean(?string $value, int $limit): ?string
    {
        return self::limit(self::normalize($value), $limit);
    }

    private static function limit(?string $value, int $limit): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $limit, 'UTF-8');
    }

    private static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Invalid UTF-8 would make every regex below fail outright; substitute rather than
        // drop the whole value, since the readable part is still the useful part.
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        // Cc control, Cf format, Zl line separator, Zp paragraph separator, Cs surrogate.
        // A control character between two words becomes a space rather than gluing them.
        $value = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $value) ?? '';
        $value = preg_replace('/[\p{Cf}\p{Cs}]+/u', '', $value) ?? '';
        $value = trim(preg_replace('/ {2,}/', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}

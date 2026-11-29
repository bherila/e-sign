<?php

declare(strict_types=1);

namespace App\Mail;

use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Identity\Branding\Brand;
use App\Domain\Identity\Branding\LogoStore;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Mime\Email;

/**
 * Shared shape for every transactional message.
 *
 * A Mailable here is a renderer and nothing else. It gets one MailContext, it renders one
 * Markdown view, and it neither queues itself nor decides who it is addressed to — the
 * outbox job owns queueing and the sender sets the recipient, so there is exactly one place
 * that knows how a message is delivered and one row that records that it was.
 *
 * Requirements are declared per subclass and checked in this constructor. That matters for
 * more than tidiness: MailOutbox builds the Mailable at enqueue time to learn its subject,
 * so a message with no signing link is rejected in the caller's stack trace instead of
 * being discovered by a queue worker, three retries later, as a blank paragraph that has
 * already been sent.
 *
 * The templates carry no remote images, no remote stylesheets, and no tracking pixel: a
 * transactional mail about an agreement should not also report when the agreement was read,
 * and a message that fetches nothing renders identically in a client with remote content
 * blocked. A workspace logo is the one image, and it travels *inside* the message as an inline
 * part, so it is shown without fetching anything.
 *
 * Branding ({@see withBrand()}) changes who the message appears to be from — the From *name*,
 * never the From address, which stays the deployment's verified sender — where replies go, the
 * header, the sign-off and a support line. It changes nothing about what the message says an
 * agreement is or who seals it.
 *
 * The context reaches the view as a MailCopy, never as the MailContext itself, because Blade
 * escapes HTML and these are Markdown templates — see MailCopy for what that lets an
 * untrusted decline reason do otherwise. The property below is protected for that reason and
 * not merely for tidiness: Mailable exposes every *public* property to the view and it wins
 * over anything passed through `with()`, so a public `$context` would silently put the
 * unescaped object back in the template's hands.
 */
abstract class OutboundMailable extends Mailable
{
    /** Beyond this the subject is truncated; mail clients elide it anyway. */
    private const MAX_SUBJECT_TITLE_LENGTH = 120;

    /**
     * Ceiling for every *other* interpolated subject component.
     *
     * Shorter than the title's, because a name or a reference in a subject is context rather
     * than content. Only the title used to be bounded, so a long workspace name — the sender
     * name an invitation falls back to — made every subject overflow the `VARCHAR(255)`
     * column and threw inside `MailOutbox::enqueue()`, silently stopping invitations for that
     * workspace (docs/security/review-2026-09.md finding D-9).
     */
    private const MAX_SUBJECT_PART_LENGTH = 60;

    /** The workspace brand this message is sent under, when its row names a workspace. */
    protected ?Brand $workspaceBrand = null;

    /** Bytes of the inline logo, read once when the brand is applied. */
    private ?string $logoBytes = null;

    private const LOGO_CID = 'brand-logo';

    public function __construct(protected readonly MailContext $context)
    {
        $missing = $context->missing($this->requiredFields());

        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf(
                '%s cannot be rendered: the mail context is missing %s.',
                static::class,
                implode(', ', $missing),
            ));
        }
    }

    /**
     * MailContext field names this template cannot render without.
     *
     * @return string[]
     */
    abstract protected function requiredFields(): array;

    /**
     * The subject, derived from the context so the value stored on `outbound_mails.subject`
     * is the value that goes out rather than a second copy that can drift from it.
     *
     * Built from the raw context, not the escaped copy: a subject is a header, never
     * Markdown, and backslashes added for CommonMark's benefit would be read literally by
     * every mail client.
     */
    abstract public function subjectLine(): string;

    /** Blade view under resources/views/mail, rendered as Markdown mail. */
    abstract protected function markdownView(): string;

    /**
     * Send this message under a workspace's brand. Called by the sender with the brand of the
     * workspace the outbound row belongs to; a message without one keeps the deployment's.
     */
    public function withBrand(Brand $brand, ?LogoStore $logos = null): static
    {
        $this->workspaceBrand = $brand;
        $this->logoBytes = $brand->hasLogo() && $logos !== null && $brand->logoStorageKey !== null
            ? $logos->read($brand->logoStorageKey)
            : null;

        if ($this->logoBytes !== null) {
            $bytes = $this->logoBytes;
            $mime = (string) $brand->logoMimeType;
            $this->withSymfonyMessage(static function (Email $email) use ($bytes, $mime): void {
                $email->embed($bytes, self::LOGO_CID, $mime);
            });
        }

        return $this;
    }

    public function envelope(): Envelope
    {
        $brand = $this->workspaceBrand;
        $fromAddress = trim((string) config('mail.from.address'));

        return new Envelope(
            // The From address is always the deployment's own; only the display name is the
            // workspace's. A workspace cannot make mail claim a domain this service cannot send as.
            from: $brand !== null && $fromAddress !== ''
                ? new Address($fromAddress, $this->headerSafe($brand->emailFromName ?? $brand->name))
                : null,
            replyTo: $brand?->emailReplyTo !== null ? [new Address($brand->emailReplyTo)] : [],
            subject: $this->subjectLine(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: $this->markdownView(),
            with: [
                'context' => MailCopy::from($this->context),
                'brand' => $this->brand(),
                // Workspace-supplied text goes through the same Markdown escaping as the context
                // (MailCopy): Blade escapes HTML, not Markdown, so a display name of
                // `![x](https://…)` would otherwise become a remote image in the body or footer.
                // `headerName` is the one raw value, for the header cell and the logo's alt text,
                // which the layout inserts as HTML without parsing Markdown.
                'branding' => [
                    'name' => MailCopy::escape($this->workspaceBrand?->name ?? $this->brand()),
                    'headerName' => $this->workspaceBrand?->name ?? $this->brand(),
                    'productName' => MailCopy::escape($this->brand()),
                    'isWorkspaceBrand' => $this->workspaceBrand !== null && $this->workspaceBrand->isWorkspaceBrand(),
                    'logoCid' => $this->logoBytes !== null ? self::LOGO_CID : null,
                    'supportText' => MailCopy::escape($this->workspaceBrand !== null
                        ? $this->workspaceBrand->supportText
                        : $this->deploymentSupportText()),
                ],
            ],
        );
    }

    private function deploymentSupportText(): ?string
    {
        $text = trim((string) config('esign.branding.support_text', ''));

        return $text === '' ? null : $text;
    }

    /** A display name never carries a line break into a header. */
    private function headerSafe(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    /**
     * The deployment's name, from APP_NAME. Branding is a setting, not a constant: this is
     * self-hosted software and the installation is not called "eSign" everywhere.
     */
    protected function brand(): string
    {
        $brand = trim((string) config('app.name'));

        return $brand === '' ? 'eSign' : $brand;
    }

    protected function title(): string
    {
        return Str::limit($this->context->agreementTitle, self::MAX_SUBJECT_TITLE_LENGTH);
    }

    /** Any other context value going into a subject line. See MAX_SUBJECT_PART_LENGTH. */
    protected function subjectPart(?string $value): string
    {
        return Str::limit((string) $value, self::MAX_SUBJECT_PART_LENGTH);
    }
}

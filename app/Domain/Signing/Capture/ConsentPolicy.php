<?php

declare(strict_types=1);

namespace App\Domain\Signing\Capture;

use App\Domain\Signing\Envelopes\EnvelopeFactory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The electronic-signature consent notice a guest is shown before they can assent.
 *
 * The text lives in the repository, at `resources/views/signing/consent.md`, and not in the
 * database. A consent notice is drafted and approved outside this application — by counsel,
 * for a deployment — and it is reviewed, diffed, and released like code. Putting it in a
 * table would make "what were people shown last March?" a question about backups, and would
 * add a field a compromised administrator could rewrite between a signer reading it and the
 * attestation recording that they read it.
 *
 * Which *version* was displayed is a different question, and the envelope already answers
 * it: `envelopes.consent_policy_version` is snapshotted at creation and copied onto the
 * attestation. {@see self::VERSION} names the text in this release, so the page can say
 * whether an envelope's recorded version is the text on disk, and hands that answer to the
 * page rather than resolving it silently ({@see ConsentText}).
 *
 * The version is a constant beside the files rather than deployment configuration: the text
 * and its name ship together, so no deployment can show one notice under another's name. A
 * new template version and a new agreement always record it ({@see EnvelopeFactory}).
 *
 * The Markdown is converted with the framework's own CommonMark configuration and no raw
 * HTML passthrough, so a file edited into containing a `<script>` renders as the characters
 * of one. That matters less than the file being in the repository at all, but the two
 * together mean the notice cannot become an injection point.
 */
final class ConsentPolicy
{
    /** The notice a signer is shown, relative to the application root. */
    public const PATH = 'resources/views/signing/consent.md';

    /**
     * The notice an approver is shown (issue #169). An approver records an approval rather than
     * a signature, so the signer's notice — "you are placing your electronic signature" — would
     * describe an act they are not performing.
     *
     * One version string covers both files: {@see self::VERSION} names the pair, and a
     * substantive change to either is a new version. Which of the two a person was shown is
     * then the recorded version plus their designation, which the attestation's field schema
     * digest already binds.
     */
    public const APPROVAL_PATH = 'resources/views/signing/consent-approval.md';

    /**
     * The version of the notice pair in this release.
     *
     * Change it in the same commit as any substantive change to either file. Agreements already
     * sent keep the version they recorded; the signing page then says their text has moved on
     * and refuses the assent, and the sender recreates them from a template version published
     * under this one.
     */
    public const VERSION = '2026-12-01';

    public function __construct(
        private readonly Filesystem $files,
    ) {}

    /** The version the text on disk is. */
    public function textVersion(): string
    {
        return self::VERSION;
    }

    /**
     * The notice, ready to render, paired with the envelope's recorded version.
     *
     * Fails loudly when the file is missing. A signing page that renders an empty consent
     * panel and still accepts an assent would be recording agreement to nothing, which is
     * the one failure mode this whole module exists to prevent.
     */
    public function forRecordedVersion(string $recordedVersion, bool $approval = false): ConsentText
    {
        return new ConsentText($recordedVersion, $this->textVersion(), $this->html($approval));
    }

    public function markdown(bool $approval = false): string
    {
        $relative = $approval ? self::APPROVAL_PATH : self::PATH;
        $path = base_path($relative);

        if (! $this->files->isFile($path)) {
            throw new RuntimeException(
                'The consent notice is missing from '.$relative.'. A signing page cannot take '
                .'an assent it has no text to display.',
            );
        }

        return $this->files->get($path);
    }

    public function html(bool $approval = false): string
    {
        // `html_input: 'escape'` rather than the default: the file is trusted, and it is
        // still cheaper to make that assumption unnecessary than to rely on it.
        return Str::markdown($this->markdown($approval), ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Exceptions\GuestAccessDenied;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Mints, rotates, and retires the credential a recipient reaches an envelope with.
 *
 * One recipient has at most one live invitation. Issuing a second revokes the first, which
 * is what makes "resend the link" mean something: the address that received the earlier mail
 * loses the ability to sign, so a message forwarded to the wrong person stops working the
 * moment the sender notices and reissues. Keeping both alive would make every resend widen
 * the set of people who can execute the agreement.
 *
 * This class mints URLs and does not send anything. docs/delivery/mail.md's invitation
 * Mailable takes an already-authorized URL string and neither builds nor signs one, and the
 * split is what keeps a mail template out of the set of files that have to be reviewed like
 * a credential issuer.
 *
 * Every decision is audited. The payloads name the invitation's `public_id`, the recipient,
 * and the envelope, and never the token or the URL — a credential in an append-only table
 * is a credential nobody can withdraw.
 */
final class InvitationIssuer
{
    /**
     * Longest TTL an explicit argument may ask for: 90 days.
     *
     * A ceiling rather than a validation nicety. An invitation is a bearer credential in a
     * mailbox, and a caller that asks for a two-year one has almost certainly made an
     * arithmetic mistake; refusing is better than silently minting it.
     */
    public const MAX_TTL_HOURS = 2_160;

    public function __construct(
        private readonly Repository $config,
        private readonly UrlGenerator $url,
        private readonly AuditRecorder $audit,
        private readonly SigningSessionCloser $closer,
    ) {}

    /**
     * A fresh credential for this recipient, revoking any that were live.
     *
     * @param  int|null  $ttlHours  Defaults to `esign.signing.invitation_ttl_hours`.
     */
    public function issue(
        EnvelopeRecipient $recipient,
        ?int $ttlHours = null,
        ?User $issuedBy = null,
    ): IssuedInvitation {
        return $this->mint($recipient, $ttlHours, $issuedBy, 'superseded');
    }

    /**
     * The same operation, named for what a sender is doing when they ask for it again.
     *
     * Kept as a separate entry point rather than a flag because the audit trail should say
     * "reissued" where a person pressed a resend button, and "issued" where the envelope was
     * sent. Both revoke what came before; only the recorded reason differs.
     */
    public function reissue(
        EnvelopeRecipient $recipient,
        ?int $ttlHours = null,
        ?User $issuedBy = null,
    ): IssuedInvitation {
        return $this->mint($recipient, $ttlHours, $issuedBy, 'reissued');
    }

    /**
     * Withdraw every live credential for a recipient without minting a replacement.
     *
     * Returns how many rows were affected, so a caller can tell "revoked one" from "there
     * was nothing to revoke" instead of assuming.
     */
    public function revokeAllFor(EnvelopeRecipient $recipient, string $reason): int
    {
        $now = CarbonImmutable::now();

        $revoked = RecipientInvitation::query()
            ->where('recipient_id', $recipient->getKey())
            ->live($now)
            ->update([
                'revoked_at' => $now,
                'revoked_reason' => mb_substr($reason, 0, 64),
                'updated_at' => $now,
            ]);

        if ($revoked > 0) {
            $this->audit->record(
                AuditActor::system('signing.invitations'),
                'signing.invitation.revoked',
                $recipient,
                ['count' => $revoked, 'reason' => $reason],
            );
        }

        return $revoked;
    }

    /**
     * Find the live invitation a presented token stands for.
     *
     * The envelope is checked against the row rather than trusted from the path: the URL
     * carries both, and a token minted for one envelope must not be replayable against
     * another by editing the identifier next to it.
     *
     * A malformed token never reaches the database — {@see SigningToken::looksWellFormed()}
     * costs a regular expression and turns a scanner hammering the path into no query at
     * all — and every failure below returns the same coarse refusal to the caller.
     *
     * @throws GuestAccessDenied
     */
    public function resolve(Envelope $envelope, #[SensitiveParameter] string $token): RecipientInvitation
    {
        $invitation = $this->lookup($envelope, $token);

        if ($invitation === null) {
            throw GuestAccessDenied::unknownInvitation();
        }

        $refusal = $invitation->refusalReason();

        if ($refusal !== null) {
            throw GuestAccessDenied::invitationNotLive($refusal);
        }

        return $invitation;
    }

    /**
     * The invitation a presented token stands for, when the only thing wrong with it is that
     * it has been spent: consumed, not revoked, and not past its own expiry. Null otherwise.
     *
     * This is what lets the original mail link lead back into the session it started
     * (`SigningLandingController::show()`), and it is deliberately narrower than "any refusal".
     * A revoked invitation was withdrawn by somebody — a sender, a reissue, the compatibility
     * resolver — and an expired one has outlived the window the sender granted; neither is a
     * link its holder should be able to follow anywhere. Read-only: it finds a row and changes
     * nothing, so it is safe on a GET.
     */
    public function findSpent(Envelope $envelope, #[SensitiveParameter] string $token): ?RecipientInvitation
    {
        $invitation = $this->lookup($envelope, $token);

        return $invitation !== null && self::isOnlySpent($invitation) ? $invitation : null;
    }

    /**
     * {@see self::findSpent()}, by the token's verifier rather than the token.
     *
     * For the queued half of the spent-link flow (`SpentLinkReverification`), which is handed
     * the SHA-256 verifier — the value `recipient_invitations.token_hash` already holds — so the
     * plaintext credential never reaches a queue payload.
     */
    public function findSpentByVerifier(int $envelopeId, string $tokenHash): ?RecipientInvitation
    {
        $invitation = RecipientInvitation::query()
            ->where('token_hash', $tokenHash)
            ->where('envelope_id', $envelopeId)
            ->with('recipient')
            ->first();

        return $invitation !== null && self::isOnlySpent($invitation) ? $invitation : null;
    }

    /** Consumed, and nothing else: not revoked, and not past its own expiry. */
    public static function isOnlySpent(RecipientInvitation $invitation): bool
    {
        return $invitation->refusalReason() === 'consumed'
            && $invitation->expires_at->greaterThan(CarbonImmutable::now());
    }

    /**
     * Withdraw a spent invitation, so the link stops leading anywhere at all.
     *
     * {@see self::revokeAllFor()} touches only live invitations, because a spent one used to
     * be inert. It is not any more: a spent link reaches its own session again from the browser
     * that spent it, and can ask for a code to re-verify the mailbox from another one. So when
     * the mailbox is proved again through that link, the link is retired with the reason, and
     * it can do neither again. Returns false when the row was already revoked.
     */
    public function revokeSpent(RecipientInvitation $invitation, string $reason): bool
    {
        $now = CarbonImmutable::now();

        $revoked = RecipientInvitation::query()
            ->whereKey($invitation->getKey())
            ->whereNotNull('consumed_at')
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'revoked_reason' => mb_substr($reason, 0, 64),
                'updated_at' => $now,
            ]);

        if ($revoked !== 1) {
            return false;
        }

        $invitation->forceFill(['revoked_at' => $now, 'revoked_reason' => mb_substr($reason, 0, 64)]);

        $this->audit->record(
            AuditActor::system('signing.invitations'),
            'signing.invitation.revoked',
            $invitation,
            ['count' => 1, 'reason' => $reason, 'spent' => true],
        );

        return true;
    }

    /**
     * Withdraw every spent invitation a recipient holds, for the same reason as
     * {@see self::revokeSpent()}: a correction of the recipient's address means the mailbox those
     * links went to is no longer theirs, and a spent link must not be able to ask for a code on
     * their behalf. Returns how many rows were affected.
     */
    public function revokeAllSpentFor(EnvelopeRecipient $recipient, string $reason): int
    {
        $now = CarbonImmutable::now();

        $revoked = RecipientInvitation::query()
            ->where('recipient_id', $recipient->getKey())
            ->whereNotNull('consumed_at')
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'revoked_reason' => mb_substr($reason, 0, 64),
                'updated_at' => $now,
            ]);

        if ($revoked > 0) {
            $this->audit->record(
                AuditActor::system('signing.invitations'),
                'signing.invitation.revoked',
                $recipient,
                ['count' => $revoked, 'reason' => $reason, 'spent' => true],
            );
        }

        return $revoked;
    }

    /**
     * The row a presented token's verifier matches on this envelope, whatever its state.
     *
     * A malformed token never reaches the database.
     */
    private function lookup(Envelope $envelope, #[SensitiveParameter] string $token): ?RecipientInvitation
    {
        if (! SigningToken::looksWellFormed($token)) {
            return null;
        }

        return RecipientInvitation::query()
            ->where('token_hash', SigningToken::hash($token))
            ->where('envelope_id', $envelope->getKey())
            ->with('recipient')
            ->first();
    }

    /**
     * Mark an invitation as spent.
     *
     * Called only from the explicit POST that establishes a session, never from a GET —
     * that is the whole of AGENTS.md's "GET is harmless" as far as this table is concerned.
     * The compare-and-swap on `consumed_at IS NULL` is what makes two simultaneous POSTs
     * produce one session rather than two: the loser sees zero affected rows and is told the
     * credential is spent.
     */
    public function consume(RecipientInvitation $invitation): bool
    {
        $now = CarbonImmutable::now();

        $consumed = RecipientInvitation::query()
            ->whereKey($invitation->getKey())
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->update(['consumed_at' => $now, 'updated_at' => $now]);

        if ($consumed !== 1) {
            return false;
        }

        $invitation->forceFill(['consumed_at' => $now]);

        $this->audit->record(
            AuditActor::system('signing.invitations'),
            'signing.invitation.consumed',
            $invitation,
            ['recipient' => $invitation->recipient?->public_id, 'envelope_id' => $invitation->envelope_id],
        );

        return true;
    }

    /**
     * The absolute URL a given plaintext token addresses. One definition, used everywhere.
     *
     * Rooted at `APP_URL`, not at whatever the current request's `Host` header said. There is
     * no `TrustHosts` in this application, so any `Host` is accepted; with
     * `QUEUE_CONNECTION=sync` the mail-scheduling job runs inline in the request that sent the
     * envelope, and the URL generator's root is then `$request->getSchemeAndHttpHost()`. That
     * put an attacker-chosen host into a mailed invitation carrying a live 43-character token
     * (docs/security/review-2026-09.md finding X-4). Under the documented
     * `QUEUE_CONNECTION=database` a worker roots the generator at `APP_URL` already, so this
     * makes the safe case the only case rather than the usual one.
     */
    public function urlFor(Envelope $envelope, #[SensitiveParameter] string $token): string
    {
        $root = rtrim((string) $this->config->get('app.url', ''), '/');

        $path = $this->url->route('signing.landing', [
            'envelope' => $envelope->public_id,
            'token' => $token,
        ], absolute: false);

        if ($root === '') {
            // No configured origin is a deployment error, not something to paper over with
            // the request's own idea of where it is.
            throw new InvalidArgumentException(
                'app.url is empty, so an invitation URL cannot be built. Set APP_URL.',
            );
        }

        return $root.$path;
    }

    private function mint(
        EnvelopeRecipient $recipient,
        ?int $ttlHours,
        ?User $issuedBy,
        string $supersedeReason,
    ): IssuedInvitation {
        $envelope = $recipient->envelope()->first();

        if (! $envelope instanceof Envelope) {
            // A recipient with no envelope is a corrupted row, not a request problem.
            throw (new ModelNotFoundException)->setModel(Envelope::class, [$recipient->envelope_id]);
        }

        $hours = $this->ttlHours($ttlHours);
        $token = SigningToken::generate();
        $expiresAt = CarbonImmutable::now()->addHours($hours);

        $invitation = DB::transaction(function () use ($recipient, $envelope, $token, $expiresAt, $issuedBy, $supersedeReason): RecipientInvitation {
            EnvelopeRecipient::query()->whereKey($recipient->getKey())->lockForUpdate()->firstOrFail();
            $this->revokeAllFor($recipient, $supersedeReason);

            // Consumption already retired the link, but its signing session can still be open.
            SigningSession::query()
                ->where('recipient_id', $recipient->getKey())
                ->whereNull('ended_at')
                ->where('expires_at', '>', CarbonImmutable::now())
                ->lockForUpdate()
                ->get()
                ->each(fn (SigningSession $session) => $this->closer->end($session, $supersedeReason));

            return RecipientInvitation::query()->create([
                'recipient_id' => $recipient->getKey(),
                'envelope_id' => $envelope->getKey(),
                'token_hash' => SigningToken::hash($token),
                'expires_at' => $expiresAt,
                'issued_by' => $issuedBy?->getKey(),
            ]);
        });

        $this->audit->record(
            $issuedBy === null
                ? AuditActor::system('signing.invitations')
                : AuditActor::user($issuedBy),
            'signing.invitation.'.($supersedeReason === 'reissued' ? 'reissued' : 'issued'),
            $invitation,
            [
                'recipient' => $recipient->public_id,
                'envelope' => $envelope->public_id,
                'expires_at' => $expiresAt->toIso8601String(),
                'ttl_hours' => $hours,
            ],
        );

        return new IssuedInvitation(
            $invitation,
            $this->urlFor($envelope, $token),
            $expiresAt,
        );
    }

    private function ttlHours(?int $requested): int
    {
        $hours = $requested ?? (int) $this->config->get('esign.signing.invitation_ttl_hours', 168);

        if ($hours < 1 || $hours > self::MAX_TTL_HOURS) {
            throw new InvalidArgumentException(
                'An invitation lifetime must be between 1 and '.self::MAX_TTL_HOURS.' hours; got '.$hours.'.',
            );
        }

        return $hours;
    }
}

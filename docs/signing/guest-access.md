# Guest recipient access

External signers are recipients, not application administrators. They have no account, no
workspace membership, and no password, and they still have to be able to read an agreement and
execute it. This is how.

| | |
|---|---|
| Credentials and sessions | `app/Domain/Signing/Sessions/` |
| Consent and signature capture | `app/Domain/Signing/Capture/` |
| HTTP surface | `app/Http/Controllers/Signing/`, `app/Http/Requests/Signing/`, `routes/signing.php` |
| The signer's page | `resources/js/signing/`, `resources/views/signing/` |
| Consent notice | `resources/views/signing/consent.md`; an approver's, `consent-approval.md` |
| Configuration | `config/esign.php`, `signing.*` |
| Tests | `tests/Feature/Signing/Guest*`, `tests/Feature/Signing/HarmlessGetTest.php`, `tests/Feature/Signing/OtpVerificationRaceTest.php`, `tests/Feature/Signing/RefusalDisclosureTest.php`, `tests/Feature/Signing/SpentLinkReverifyTest.php`, `tests/Unit/Signing/` |
| Specification | `docs/HANDOFF.md` sections 5 and 8; `docs/signing/state-machine.md` |

Nothing here decides anything about signing. Every rule about who may act, when, what is
frozen, and what an acceptance means lives in `EnvelopeStateMachine`
(`docs/signing/state-machine.md`), which the guest UI, the native API, and the
Firma-compatible facade all call. This module answers one narrower question: *is this person
allowed to be here at all, and what did they actually see?*


## The flow

```
mail                GET /sign/{envelope}/{token}            landing page. reads three rows.
                    ─────────────────────────────           consumes nothing. safe for a scanner.
                              │  Continue
                              ▼
                    POST /sign/{envelope}/{token}/start     ── OTP required? ──▶ mails a code,
                    ─────────────────────────────────           re-renders with a code box
                              │                                        │
                              │  ◀───────────────────────── code accepted
                              ▼
                    consumes the invitation, writes a signing_sessions row,
                    sets the esign_signing cookie, 303 ▶
                              │
                              ▼        GET /sign/{envelope}/{token} again, spent, from the
                                       browser holding the session it started: 303 ▶ here
                    GET  /sign/{envelope}/session           the document, the fields, the consent
                    GET  /sign/{envelope}/session/document  the review revision's bytes
                    POST /sign/{envelope}/session/values    saves values. signs nothing.
                    POST /sign/{envelope}/session/accept    the assent
                    POST /sign/{envelope}/session/decline   the refusal
```

A refused invitation link offers one more way on, for a signer whose link was spent in another
browser:

```
POST /sign/{envelope}/{token}/code         the same neutral page for every token; a queued job
                                           mails a code only for a spent link that may re-verify
POST /sign/{envelope}/{token}/code/verify  mints an invitation, spends it, opens a session, 303 ▶
```

And the compatibility route, which is the only way a bare recipient identifier leads anywhere:

```
GET  /signing/{recipientPublicId}          a form asking for the address. reveals nothing.
POST /signing/{recipientPublicId}          mails a code, if the address is the right one
POST /signing/{recipientPublicId}/verify   mints an invitation, spends it, opens a session, 303 ▶
```


## GET is harmless, and why that is a hard rule

A recipient's mail provider fetches every URL in a message before the recipient sees it. So do
link expanders, archivers, corporate mail gateways, and the recipient's own browser
prefetching on hover. Any GET with a side effect on this surface is therefore a signature
applied by a robot, and AGENTS.md states the rule without qualification: *signing pages never
apply signatures, consume one-shot tokens, or advance recipients on GET.*

There are four GETs, they read rows and render, and
`tests/Feature/Signing/HarmlessGetTest.php` fetches every one of them twice and asserts the
envelope, every recipient, every field value, every attestation, every invitation, every OTP
challenge, and the outbox are byte-identical afterwards. A separate test pins the list of GET
route names, so adding a fifth forces somebody to come back here.

The one thing a GET does change is a live session's `expires_at`, which slides on each
authorized request to the session pages. (The landing GET that sends a spent link back to its
session, below, does not slide it.) That is a deliberate exception and is called out in the test: it changes
when a browser tab stops working and nothing about the agreement. The alternative — a fixed
window — logs out the person reading a forty-page contract carefully, who is the last person
this product should interrupt.


## The two credentials

### The invitation

`recipient_invitations` holds a SHA-256 verifier and never the token. The plaintext is 256 bits
from `random_bytes`, base64url-encoded, returned exactly once to whatever will mail it, and
after that no database dump, support screen, or log line can reconstruct it.

The hash is a bare SHA-256 rather than a password hash, deliberately. bcrypt and argon2 exist
to slow an attacker guessing a low-entropy human secret; there is nothing here to guess, so a
slow KDF buys no security and costs a unique index — lookup becomes a scan that verifies every
row instead of a single indexed read.

- **Scope.** One recipient, one envelope. `envelope_id` is stored alongside `recipient_id` and
  checked against the URL, so a token minted for one envelope cannot be replayed against
  another by editing the identifier next to it.
- **Expiry.** `signing.invitation_ttl_hours`, 168 by default. Long enough to survive a weekend
  and an out-of-office; short enough that a forwarded mail from last quarter is not a signing
  credential.
- **Rotation.** Issuing revokes every live invitation for that recipient. That is what makes
  "resend the link" mean something: the address that received the earlier mail loses the
  ability to sign. Keeping both alive would make every resend widen the set of people who can
  execute the agreement. `InvitationIssuer::reissue()` is the same operation named for what a
  sender is doing, so the audit trail can say which happened. A sender's resend
  (`InvitationResender`) also withdraws the recipient's spent links, which could otherwise still
  ask for a code ([below](#carrying-on-in-another-browser-re-verifying-the-mailbox-from-a-spent-link)).
- **One shot.** `POST …/start` consumes it, with a compare-and-swap on `consumed_at IS NULL`,
  so two simultaneous submissions produce one session and the loser is told the credential is
  spent.

### The session

`signing_sessions` holds a verifier for the value in the `esign_signing` cookie, the same way
and for the same reason.

| Cookie attribute | Value | Why |
|---|---|---|
| `Domain` | unset | Host-only. A registrable-domain cookie goes to every subdomain, including ones this application does not run on. |
| `Path` | `/sign` | The compatibility surface at `/signing/…` does not match — path matching needs a `/` boundary — so it never sees a credential it has no use for. |
| `HttpOnly` | yes | The page runs JavaScript; the credential is not JavaScript's business. |
| `SameSite` | `Lax` | The invitation arrives as a link in a mail client: a cross-site top-level GET. `Strict` drops the cookie on exactly that navigation. |
| `Secure` | production, or wherever `session.secure` is set | Local development over `http://localhost` still has to work. |
| `Expires` | session cookie | Closing the browser drops it. The row is the authority and expires on its own clock. |

`signing_sessions.public_id` is what `recipient_attestations.session_ref` records. It is a
ULID and deliberately not the cookie value: the cookie is a bearer credential and must not
appear in an evidence record, and the evidence record has to stay readable after the
credential is gone. It is also the idempotency key for an acceptance
(`docs/ARCHITECTURE.md` invariant 7), so a double-submitted form produces one attestation.

`RequireSigningSession` is the single gate. It checks the cookie, the row's liveness, and that
the row's envelope is the envelope in the URL — a live session for one agreement is not an
authorization for another. It deliberately does *not* check eligibility: somebody who has
already signed, or whose turn has not come, still needs to load the page and be told so.

### What a refusal names

A refusal names the agreement only to a caller who has shown a live credential for it. The
envelope identifier is in every URL on this surface, so it ends up in browser history,
screenshots and support tickets, and holding it proves nothing.

| Refusal | Title shown |
|---|---|
| `RequireSigningSession`: no cookie, a dead one, or a live one for another envelope | never |
| Landing page or Continue, token does not resolve (unknown, spent, revoked, expired) | no |
| Landing page or Continue, token resolves but the recipient cannot act now | yes |
| Rate limited on Continue before the token was looked up | no |
| Landing page, token spent, and the browser holds the live session it started | no page: a 303 to that session |
| "Send me a code" pressed, or its code entered, on any token | no |

The pages themselves are the same wording either way; only the title line, and the `<title>`
element that would otherwise repeat it, differ. `tests/Feature/Signing/RefusalDisclosureTest.php`
checks the HTML and the view data for each case.


### Coming back through the mail link

Continue spends the invitation, so a signer who closes the tab and clicks the link in their mail
again presents a consumed token. When the browser they click it in is the one that pressed
Continue, `SigningLandingController::show()` sends them back to their session with a `303` to
`signing.session.show` instead of refusing. All of these must hold, or the outcome is the same
refusal as before, on the same page:

- the invitation is **consumed** and nothing else: not revoked, and not past its own
  `expires_at` (`InvitationIssuer::findSpent()`). A revoked link was withdrawn by somebody,
  and an expired one has outlived what the sender granted; neither leads anywhere, live
  session or not;
- the request carries the `esign_signing` cookie, and it names a session that has not ended or
  expired (`SigningSessionManager::resumableFrom()`);
- that session covers the invitation's envelope **and** its recipient, and
  `signing_sessions.invitation_id` is this invitation. A session started from a newer link, or
  through the compatibility resolver, is not reached through an older link.

No cookie, an ended or expired session, another envelope's session, another recipient's, or one
from another link: each gets the refusal page, byte-identical to an unknown token's, with no
title. The redirect itself names nothing either.

It adds no access. The session page is opened by that cookie alone; the redirect only saves the
signer from knowing its address. It is a read: nothing is consumed, no session is started, the
session's `expires_at` and `last_seen_at` are **not** slid (that happens only on the session
pages), no cookie is set, no mail is sent, and nothing is audited. A mail scanner holds no
signing cookie and gets the refusal. `tests/Feature/Signing/GuestLinkResumeTest.php` covers
each case, and `HarmlessGetTest` fetches the spent link with its session twice.

### Carrying on in another browser: re-verifying the mailbox from a spent link

The resume above only helps the browser that pressed Continue. A signer who opened the link on
their phone and comes back to it on a laptop presents a spent token with no matching session,
and gets the refusal. The refusal page for an invitation link therefore carries a **Send me a
code** button. Pressing it proves the mailbox again and opens a session in this browser, without
waiting for the sender to resend (`App\Domain\Signing\Sessions\SpentLinkReverification`,
`SpentLinkReverifyController`).

**The button says nothing.** It is on the refusal page for every refused invitation link,
whatever the reason: unknown, spent, revoked, expired, or a token that never existed. It is a
CSRF-protected POST to `/sign/{envelope}/{token}/code`, carrying the token from the URL and
nothing else. The only difference between two refusal pages is the token in the form's action,
which is the URL the visitor is already holding.

**The reply says nothing either.** Every press gets the same page: "If this link can still be
used, we've sent a code to the address it was sent to." It has the same status, the same headers
and the same cookies, byte for byte apart from the CSRF token, and no title, sender, recipient or
address. The `esign_otp_flow` cookie (path `/sign`) is set in every case, as the compatibility
resolver sets it whether or not the address matched. `SpentLinkReverifyTest` compares the body,
the headers and the cookies' names and attributes for an unknown, a spent, a revoked and an
expired token.

**The time it took says nothing.** The request that answers the press does not look the token up.
It counts the press against the per-client ceiling, queues `SendSpentLinkCode` carrying the
token's SHA-256 verifier (never the token), the flow cookie's keyed digest and the client's keyed
address digest, and renders the page. That is the same work for every token, so the response time
does not depend on it. The decision, and the writes and the mail that follow it, happen in the
job, on the mail queue (`ESIGN_MAIL_QUEUE`), after the caller has had its answer. A deployment
that runs jobs inline (`QUEUE_CONNECTION=sync`) runs the job once the response has been handed
back (`dispatch()->afterResponse()`), so under PHP-FPM the caller is not waiting for it either.

**When a code is mailed.** Only when all of these hold, read under the envelope and recipient
locks a contact correction takes:

- the token is a spent invitation and nothing else: consumed, not revoked, not past its own
  `expires_at` (`InvitationIssuer::findSpentByVerifier()`, the same test as the resume's
  `findSpent()`);
- its recipient is the `active` one: not signed, declined, waiting for their stage, or copied;
- its envelope is still open for signing (`sent` or `in_progress`): not completed, cancelled,
  declined or expired;
- none of the limits below has been reached.

The code goes to the address on the envelope, never to anything the caller supplied. It is the
ordinary mailbox code (`OtpChallenges::issueBound()`, purpose `spent_link_reverify`): six digits,
a keyed digest, ten minutes, five attempts counted on the row, and bound to the `esign_otp_flow`
cookie of the browser that pressed the button *and* to this spent invitation. A code asked for
through one spent link does not open another, and a code typed into another browser is refused
without costing the asking browser an attempt.

**Limits.** Every one of them is silent: over a limit the page is the same and no code is mailed.

| Ceiling | Default | Counted |
|---|---|---|
| Presses per client address | 20 an hour (`ESIGN_SIGNING_OTP_REVERIFY_PER_IP_PER_HOUR`) | on every press, before anything else, for every token alike |
| Cooldown per recipient | one code a minute (`ESIGN_SIGNING_OTP_REVERIFY_COOLDOWN_SECONDS`) | only for a link that would be mailed |
| Codes per recipient | 3 an hour (`ESIGN_SIGNING_OTP_REVERIFY_PER_RECIPIENT_PER_HOUR`) | only for a link that would be mailed |
| Every mailbox code's own | per destination address and per client address | as for any code |

A new code burns the one before it, as for any code, so only the latest is open.

**The code.** `POST /sign/{envelope}/{token}/code/verify` checks it in the browser that asked, for
the link it was asked through. A wrong code, an expired or exhausted one, one never sent because
the token was not a spent link, and one entered in another browser all produce the same 422 page
with the same message; a token that is not a spent link still spends the per-client verification
budget a real check spends. The right code goes through `MailboxSessionOpener`, the code path the
compatibility resolver uses after its mailbox check: a fresh invitation is minted (revoking any
live one) and spent in the same request, the session is `link+otp` and cites the code as its
`otp_challenge_ref`, and the browser is sent to the ordinary session page with a `303`. The spent
link the code came through is then withdrawn too (`revoked_reason` `spent_link_reverified`), so
one spent link re-verifies once: afterwards it neither resumes its old session nor asks for
another code.

**Where the envelope requires a code** (`require_otp`), this code is that code: the session
records `link+otp` and cites it, and no second code is asked for, exactly as with the resolver.

**What the trail records.** `signing.otp.issued` and `signing.otp.verified` with purpose
`spent_link_reverify`; `signing.invitation.issued` for the fresh link and
`signing.invitation.revoked` (reason `spent_link_reverified`, `spent: true`) for the old one;
`signing.session.started` with `verification_method` `link+otp` and the code; and
`signing.spent_link.reverified`, whose subject is the new session and whose payload names the
spent invitation, the fresh one and the code. An acceptance made in the session carries
`email_otp` and the code, as one made after the resolver's check does.

**What it is worth, and what it is not.** It shows continued access to the mailbox the invitation
went to, the same check the link itself stood for, made again. It is not a second factor and is
not graded as one. Somebody who can read that mailbox can do this, as they could follow the link.

What remains:

- **The answer to a code is not timed as carefully as the answer to the button.** Checking a
  code for a token that is not a spent link costs one indexed lookup fewer than checking one for a
  spent link. The difference is a single query, the check is rate limited per client, and it says
  only what pressing the button and reading the mailbox would; it is stated rather than hidden.
- **Only the newest invitation re-verifies after a resend or a correction.** Minting a link
  revokes live links only, so on its own a resend would leave every spent link able to ask for a
  code, and re-verifying through one mints a newer link that revokes the one just resent. A
  sender resends because something about the earlier mail went wrong, so the earlier links should
  stop leading anywhere: a resend (`InvitationResender`, behind the sender's button, the native API
  and agent tool, and the Firma facade's `POST /signing-requests/{id}/resend`) withdraws the
  recipient's spent links too (`InvitationIssuer::revokeAllSpentFor()`, `revoked_reason`
  `invitation_resent`), in the same transaction that mints the new one. A contact correction does
  the same with reason `contact_corrected`, because the mailbox they went to is no longer the
  recipient's (a correction also ends their open sessions). A resend ends no session: the browser
  holding one carries on, but the old mail link no longer leads back into it; the resent
  invitation is the way in.
- **An unsolicited code is possible.** Anybody holding a spent link can make the recipient's
  mailbox receive a code, up to the per-recipient ceiling. They cannot use it without that mailbox.


## Mailbox codes

Off by default. Turned on per deployment (`signing.require_otp`), per workspace
(`workspaces.require_otp`), or per envelope (`envelopes.require_otp`); null means "not decided
here" and resolution is envelope, then workspace, then deployment.

**Be precise about what it is worth.** The invitation already went to that address, so a code
sent to the same address demonstrates *continued* access to the same mailbox. It is a second
check on one factor, not a second factor, and `docs/HANDOFF.md` section 9 is explicit that
email OTP plus an organizational seal is not an eIDAS advanced or qualified human signature.
The evidence model records it as `email_otp` and grades nothing.

Where it does help is the case it was added for: a forwarded invitation. Somebody sent the mail
by the recipient can follow the link; they cannot receive the code, because the code goes to
the address on the envelope and never to the address that asked for it.

- Six digits, `random_int`, ten minutes, five attempts.
- The digest is **keyed** (`KeyedDigest`), because six digits is a twenty-bit space and an
  unkeyed hash of a leaked table is reversed in milliseconds.
- **A code belongs to the attempt that asked for it.** Asking for a code sets the
  `esign_otp_flow` cookie (a random value, `HttpOnly`, `SameSite=Lax`, path `/sign` or
  `/signing` by flow) and the challenge stores its keyed digest; a session-start or spent-link
  challenge also stores the invitation it was asked for from. Entering the code, and relying on it later, only
  works from the same browser and, for a session start, the same link. A retry of that attempt
  — Continue pressed again after a request died once the code was accepted — is not asked for a
  second code. Another browser, or a newer link even in the same browser, is a new attempt and
  gets a new code. Before this, a verification counted for the recipient as a whole for ten
  minutes, so a resent or forwarded link opened in that window started a session on somebody
  else's code.
- The cookie is not a credential: it is worthless without the code, and the code is refused
  without it. The compatibility resolver sets it whether or not the stated address matched, so
  the headers say no more than the page.
- Attempts are counted on the row, so parallel requests share the budget, and reaching the
  ceiling burns the challenge rather than pausing it. An attempt is reserved with a
  compare-and-swap on the count, bounded by the ceiling, before the code is compared; a correct
  code is consumed with a compare-and-swap on `verified_at IS NULL`. Parallel wrong guesses
  therefore make at most the budgeted number of comparisons, and two correct submissions consume
  the code once. `tests/Feature/Signing/OtpVerificationRaceTest.php` interleaves verifications
  deterministically with fibers to hold both.
- A code issued by a release before the binding has no `flow_hash` and is not accepted; the
  person asks for another. That is the whole cost of the change during a deploy.
- Issuing a new code burns the outstanding one: two live codes double the guessing surface and
  make "the code I was just sent" ambiguous.
- `session_start`, `legacy_resolve` and `spent_link_reverify` codes are not interchangeable. The
  legacy code stands in for a credential the caller does not have; the session-start code sits on
  top of one they do; the spent-link code stands in for one they used up. Letting any satisfy
  another would make the weakest the effective bar for all.
- Rate limits, all through Laravel's `RateLimiter` and all keyed on digests rather than on the
  address or the client IP: issuance per destination address, issuance per client address,
  verification per client address.

**A queued code is readable by an operator, and only a queued one.** The transactional outbox
renders from a persisted context — that is what makes delivery survive a crash — so the code
has to sit in `outbound_mails.context` between the moment it is enqueued and the moment the
message goes. `OutboundMail::markSentToProvider()` then drops it.

That window is seconds under a queue worker and up to one cron interval on the shared-hosting
profile. It used to be forever: `outbound_mails` has no pruner and `RecipientEraser` rewrites
only the two name fields, so every code ever mailed stayed in the database and in every backup
— while this page said "until the row is pruned"
([`docs/security/review-2026-09.md`](../security/review-2026-09.md), finding D-4).

What remains is stated rather than glossed: the check is aimed at somebody holding a forwarded
link, not at the host administrator, and `docs/HANDOFF.md` section 8 already requires saying
that a compromised host is outside what this evidence model defends against.


## The compatibility resolver

The provider this application is compatible with addresses signing by recipient id alone:
possession of the identifier is the authorization. `docs/HANDOFF.md` section 8 refuses that —
"A public recipient UUID alone must not authorize signing … Do not sacrifice authorization to
preserve a URL construction shortcut" — and names the one way out: "A legacy
`/signing/{recipientId}` resolver can require mailbox verification."

So the identifier reaches a form and nothing else. The page shows no agreement title, no sender,
no recipient name, and no address, because anyone holding the identifier would otherwise learn
who is contracting with whom. The response after an address is submitted is byte-identical
whether the address matched or not, and a wrong code and a code that was never issued produce
the same message.

Nor does the form say whether the identifier is anybody's. `GET /signing/{recipient}` does not
look the recipient up: every well-formed ULID gets the same page, built from the URL, and a
malformed one is a 404 at the router. The two POST steps answer an identifier nobody has exactly
as they answer a wrong address and a never-issued code, spending the same per-client budgets.
The form is limited per client address — 60 fetches an hour
(`ESIGN_SIGNING_LEGACY_SHOW_PER_IP_PER_HOUR`), then a 429 with `Retry-After` — which is a fact
about the caller and says nothing about the identifier. See finding G-3 in
[`docs/security/review-2026-09.md`](../security/review-2026-09.md).

On success the resolver mints a fresh invitation and spends it in the same request, then
redirects into the ordinary session page. Doing it here rather than bouncing through the
landing page means the mailbox check that just happened is not asked for twice, and the
credential never reaches a page, a redirect, or a log. `signing_sessions.invitation_id` keeps
the chain readable afterwards. Minting also revokes any live invitation, which is the honest
consequence: this person has proved mailbox access now, and the older link in that mailbox
stops working.


## Consent and capture

The consent notice is `resources/views/signing/consent.md` — a repository file, reviewed and
diffed like code, not a database row an administrator could rewrite between somebody reading it
and the attestation recording that they read it.

Which *version* was displayed is a different question, and the envelope already answers it:
`envelopes.consent_policy_version` is snapshotted at creation, checked by the state machine on
acceptance, and copied onto the attestation. `ConsentPolicy::VERSION` names the text in this
release. It is a constant beside the files, not deployment configuration, so the text and its
name ship together and no deployment can show one notice under another's name. When an
envelope's recorded version is not the release's, the page says so in place rather than
rendering current wording under an older version's name, and the assent is refused.

The bundled policy pair is **2026-12-01**. Its signer notice names the actual
**Sign this agreement** button and the two consent boxes.

Every new agreement records the release's version, so a mismatch only arises for one created
before an upgrade. Recorded versions are never relabelled:

- An agreement **in flight** under an earlier version is refused by the page and the acceptance
  endpoint. Finish it before upgrading, or cancel it and send it again.
- A **draft** saved under an earlier version is refused at send (`consent_policy_outdated`).
  Start a new agreement.
- A **published template version** keeps the version it recorded, and an agreement is not
  created from one that is not the release's (`consent_policy_outdated`). Publish a new version
  of the template. A draft template version records the release's version again when it is
  published, because nobody has been shown anything under a draft.

The upgrade to 2026-12-01 moved every existing template version to it
(`2026_12_07_000000_move_template_versions_to_consent_notice_2026_12_01`), so templates published
under 2026-09-01 keep working. A template version only names the notice its agreements will show,
so this relabels no assent; agreements and attestations kept what they recorded.

To change the notice, edit the file or files and `ConsentPolicy::VERSION` in the same change.

An approver (field schema 1.2) is shown `resources/views/signing/consent-approval.md` instead,
because the signer's notice describes placing a signature, which an approver does not do. One
`ConsentPolicy::VERSION` names both files, and a substantive change to either is a new
version; which of the two somebody saw is the recorded version together with their designation,
which the attestation's field schema digest binds.

Two tick boxes, not one. "I have read the notice" and "I intend this to be my signature and to
be bound by it" are different statements, and `docs/HANDOFF.md` section 8 asks for explicit
adoption *and* intent. A single combined "I agree" would leave no record of which was made.

Signature and initials fields are captured two ways:

- **Typed** — the recipient's name rendered in a plain system font. This is the tab that opens.
- **Drawn** — pointer events on a canvas, mouse, pen, or touch.

Both produce a PNG data URL client-side, and both are then decoded, measured, and **re-encoded**
server-side by `SignatureImage`. Re-encoding rather than validating is the point: a validated
file stored verbatim carries its XMP block, its ICC profile, its comment segments, and anything
else that was in it into the sealed PDF, and only a trip through a pixel buffer removes that.

| Input | Outcome |
|---|---|
| PNG or JPEG within the limits | decoded, re-encoded as PNG, stored |
| `https://…/signature.png` | refused. A remote URL is a request somebody else's host serves, later, at a time nobody chose. |
| `data:image/svg+xml,…` | refused by name. SVG is a document format with scripting and external references; there is no subset of it that is "just a picture". |
| a permitted format announced as the other one | refused. Declared and sniffed types must agree. |
| HTML, or anything GD cannot decode | refused |
| over `signing.max_signature_image_bytes` (200 KB) or 2000×800 | refused, with the numbers |

There is no sanitizer anywhere and no "clean it up and carry on" branch. An allowlist of two
raster formats that both round-trip through a pixel buffer is a boundary that can be reasoned
about; a sanitizer is a promise to keep up with everyone who has ever embedded something in a
file.

**A drawing is not a signature.** `isBlank()` measures total stroke path length against a
threshold, not "are there any points", so a stray tap, a pocket touch, or a two-pixel scratch
cannot be adopted. Adoption is a separate deliberate press. `docs/HANDOFF.md` section 8: never
record a successful signature merely because a canvas is nonempty.

`signing_date` is never editable and never submitted. Its value is the owning recipient's
`recipient_attestations.accepted_at`, derived from an immutable attestation rather than copied
into a mutable table where the two could disagree.


## Saving values, and what the page may offer to sign

The page saves explicitly (`POST /sign/{envelope}/session/values`), and each save's response
carries the review the acceptance will quote: the envelope's version and material digest after
the write. Because the page adopts that review, a save has to say which review it was made
from. Every save sends `reviewed_material_sha256` and `reviewed_envelope_version`, the pair the
page is displaying, and `EnvelopeStateMachine::submitValues()` compares them with the locked
envelope before writing anything. A page showing terms the envelope no longer holds (the sender
changed a prefilled value, another party saved) is refused with `409`, `error: stale_review`,
and a `reason` (`material_values_moved` or `envelope_version_moved`, as for the acceptance).
Nothing is written and no review is returned. The page keeps the review it displayed, disables
saving and assent, and offers a reload; the reloaded page shows the current terms and the
signer reviews them again. A save without the pair fails validation.

A save may also carry `clear`, a list of field ids whose saved value is removed: how the page
says a signer emptied a box or cleared a signature pad, because `null` is not a value and is
refused as one. A clear follows every rule a value does (the field is the signer's own and
writable, the content is not frozen for it, the signer has not signed, the review is current)
and is refused for a required field with `422`, `error: field_required`, since the acceptance
would refuse the empty box anyway. Removing a value advances the envelope version and, for a
material field, the material digest, so another party's page still showing the value is refused
as stale; the digest omits absent fields, so a cleared field and one never filled hash alike.
Clearing a field that holds nothing writes nothing and does not advance the version. The
response's `field_ids` lists cleared fields beside written ones, and the page marks a clear saved
under the same edit-count rule as a value. A field may not be both set and cleared in one save.

Inputs stay editable while a save is in flight. The page counts edits per field, records the
count each save sent, and clears a field's unsaved mark only when the acknowledged count is
still the current one. An acknowledgement of an older value leaves the field unsaved, and
assent disabled, until the newer value is saved.

Assent is also disabled until every page of the agreement is displayed. A document set that
fails to load, or a page that fails to render, is reported in place with a Retry button, and
the page does not offer assent on an agreement the signer has not been shown.


## What the evidence record captures

An acceptance writes one `recipient_attestations` row, and that row *is* the acceptance
(`docs/signing/state-machine.md`). What this module contributes to it:

| Field | From | Note |
|---|---|---|
| `session_ref` | `signing_sessions.public_id` | Also the idempotency key. |
| `verification_method` | the session | `email_link` or `email_otp`. Not a claim about identity. |
| `otp_challenge_ref` | `signing_sessions.otp_challenge_ref` | The public id of the one-time code that admitted the session, or null when none was asked for (issue #166). Beside the digest, not in it: `session_ref` is already bound (raw by `esign.attestation.v1`, as its SHA-256 by `esign.attestation.v2`), and the session names the same code, so existing digests stay recomputable. A public id rather than a foreign key, because retention can purge the challenge row and the citation must outlive it. |
| `consent_policy_version` | the envelope's snapshot, echoed by the form and checked | A mismatch is `ConsentMismatch`, never a silent acceptance of current text. |
| `material_values_sha256` | echoed from what the page rendered | Refused if it has moved — `StaleReview`, a 409, and a page asking the person to read it again. |
| `accepted_at` | the server clock, UTC | Never a client timestamp. |
| `client_evidence` | `ClientEvidence`'s allowlist | `ip`, `user_agent`, `accept_language`, `channel`. Nothing else. Never exported: an `esign.attestation.v2` digest binds `client_evidence_sha256` (stored beside it), which the evidence export carries instead ([finalization.md](../evidence/finalization.md#verifying-an-export-offline)). |

`client_evidence` is an allowlist, not a scrubber: an allowlist only has to be right about what
it keeps. Deliberately absent are cookies, session identifiers, the referrer (this surface sends
none), and anything a page could compute about fonts, canvases, or hardware. It corroborates a
session and is **never** identity proof — `docs/HANDOFF.md` section 8 says so and nothing here
or downstream treats it otherwise.

The session row itself stores `ip_hash` and `user_agent_hash`, keyed digests rather than values,
so it can answer "same place the session started from?" without accumulating a browsing history.
The unhashed address reaches the attestation once, at the moment of assent, because a hash
corroborates nothing to a later reader.

Other parties' email addresses never reach the signing page. The copied field schema carries
them, so the payload replaces each with a `…@redacted.invalid` placeholder — RFC 2606 reserves
`.invalid`, and a visible placeholder says the value was withheld where a plausible substitute
would be a lie in a document somebody is about to sign against.


## Response hardening

Every response in `routes/signing.php` — the streamed PDF included — passes
`SigningSecurityHeaders`:

- `Referrer-Policy: no-referrer`. The invitation credential is in the URL path, so anything this
  page fetched from another origin would hand that origin the credential in a `Referer` header.
- `X-Frame-Options: DENY`, and `frame-ancestors 'none'` in the policy.
- A CSP with **no third-party origin**: `default-src 'self'`, `script-src 'self'` with no
  `'unsafe-inline'` or `'unsafe-eval'`, `object-src 'none'`, `base-uri 'none'`,
  `form-action 'self'`. `img-src` adds `data:` and `blob:` because a captured signature *is* a
  data URL and PDF.js paints through blobs; `worker-src` adds `blob:` because PDF.js constructs
  a real worker from one; `style-src` adds `'unsafe-inline'` because React writes element
  `style` attributes for the field overlay.
- `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, and a
  `Permissions-Policy` that switches off camera, microphone, geolocation, and the rest.

The application's global CSP names an analytics host. It does not reach this surface: Spatie's
`AddCspHeaders` returns early when a response already carries a policy, and the route middleware
— running inside it — has set one by then. A test asserts the resulting header rather than
trusting that.

PDF.js is served from this origin: the worker is bundled and its four runtime resource
directories are copied into `public/vendor/pdfjs`. Leaving any of them unset makes the library
fall back to its published CDN, which is forbidden here above all pages.

CSRF protection comes from the `web` group and a test asserts that every signing POST route
gathers `PreventRequestForgery`.

**The resolver's refusals are uniform, including its rate limits.** The per-destination-address
issuance ceiling can only be reached by an address that *matched*, so surfacing it as a 429 made
the endpoint an address-confirmation oracle: post a guessed address six times, and a 429 on the
sixth meant the guess was right. The per-client ceiling is reported, because it is a fact about
the caller; a refusal from the matched branch is swallowed and the neutral page returned, with
the ceiling still enforced. See finding G-1 in
[`docs/security/review-2026-09.md`](../security/review-2026-09.md).

**Return destinations** are validated, never reflected. A `?return=` value is used only when its
host appears in `signing.return_url_allowlist`, which is deployment configuration and empty by
default. Everything else is *ignored* — no error, because a distinguishable rejection would turn
the parameter into an oracle for the allowlist's contents and would show a signer a validation
failure about somebody else's integration seconds after they signed. Host matching is exact and
case-insensitive; there is no suffix matching, because `*.example.test` reads as a convenience
and behaves as a delegation to whoever can register a subdomain.

**Tokens are never logged.** No code path in this module writes one to a log, an exception
message, or an audit payload, and `SigningSecurityHeadersTest` asserts with `Log::spy()` that a
full landing-plus-start-plus-refusal sequence logs nothing at all.


## Threat model

| Threat | What stops it | Residual |
|---|---|---|
| A mail scanner signs the agreement | No GET has a side effect; the assent is a CSRF-protected POST behind two tick boxes. | None known. |
| A forwarded invitation is used by the wrong person | Optional mailbox OTP; reissuing revokes the forwarded credential. | With OTP off, possession of the link is the bar. That is the stated assurance class, not an accident. |
| Enumerating recipients or envelopes | ULIDs; a 43-character token pattern refused at the router; one identical refusal page for every reason; rate limits per client address. | A determined attacker learns nothing from the refusal page, and the compatibility resolver answers an identifier nobody has exactly as it answers a real one, behind a per-client limit (finding G-3 in [`docs/security/review-2026-09.md`](../security/review-2026-09.md)). A ULID is 48 bits of millisecond timestamp and **80 bits** of randomness, not 128 — the creation time of an envelope is often approximately known. 80 bits is still out of reach, and the correction matters because a threat model that rounds its own numbers up is not one to rely on. A resolver POST for a real identifier can run one more indexed query than for an unknown one; that timing difference sits behind the per-client limiters. |
| Guessing a token | 256 bits, plus a per-client start limiter. | None practical. |
| Probing tokens through "Send me a code" | The button is on every refusal page; every press gets the same page, headers and cookies and does the same work (one queued job), and the decision is made on the queue after the response. | Checking a code for a token that is not a spent link is one query cheaper than for one that is (see above). |
| Mail-bombing a recipient from a spent link | A one-minute cooldown and three codes an hour per recipient, the per-address issuance ceiling, and a per-client press ceiling. | Up to that many unsolicited codes an hour, which only the mailbox can use. |
| Guessing an OTP | 20-bit space, but five attempts per challenge, reserved atomically so parallel guesses share them, burned on exhaustion, and rate-limited issuance. | A patient attacker who can request many codes gets many five-attempt windows; the per-address issuance limit is what bounds that. |
| Using a code somebody else asked for | Bound to the asking browser's `esign_otp_flow` cookie and, for a session start or a spent link, to the link. | Somebody who holds both the forwarded link and that browser's cookie is the person the code went to, as far as this check can tell. |
| Replaying a session against another envelope | `RequireSigningSession` compares the session's envelope with the URL's. | None known. |
| Stealing the cookie via XSS | CSP with no inline script, `HttpOnly`. | An XSS in a dependency would still be serious; the CSP is the mitigation, not a guarantee. |
| Leaking the token through `Referer` | `Referrer-Policy: no-referrer`, and no third-party origin to leak to. | **The token is in a URL path.** The Docker image's nginx does not write `/sign/{envelope}/{token}` or its `/start` to the access log. Any other web server or reverse proxy in front, including the cPanel host's own web server, still does unless the operator excludes those paths; operators who retain such logs retain live credentials for their TTL. The application cannot fix that for a proxy it does not ship. |
| Open redirect after signing | Host allowlist, empty by default, plus `form-action 'self'`. | None known. |
| Signing something other than what was displayed | The acceptance echoes the material digest and envelope version; the state machine refuses if either moved. | None known. |
| An operator reading a live OTP | Not prevented. | Stated above and in `docs/HANDOFF.md` section 8: a compromised host or a hostile administrator is outside this evidence model. |
| A signature image carrying a payload into the sealed PDF | Decode and re-encode through a pixel buffer; two raster formats only. | A GD decoder vulnerability would be a real exposure; the byte and dimension ceilings bound it. |


## Mobile and accessibility

- The layout is a single column, comfortable at 375px, with its measure capped on a desktop.
  It is one column at every width deliberately: a two-pane layout collapses on a phone anyway
  and the collapse decides the reading order for you. Read it, fill it in, then agree, is the
  order the act itself has.
- **Pinch-zoom is not blocked.** The viewport meta names `width=device-width, initial-scale=1`
  and stops there — no `maximum-scale`, no `user-scalable=no`. Somebody reading a contract on a
  phone has to be able to magnify the small print, and blocking that on a page whose whole
  purpose is informed agreement would be indefensible.
- `touch-action: none` is set on the signature canvas alone, so drawing works with a finger
  while the rest of the page keeps native scrolling and zoom.
- Interactive controls carry a 44px minimum height. Checkboxes are 24px with a full-width
  label as the hit area.
- **Typing is the default signature path, not a fallback.** Somebody using a keyboard, a switch
  device, or a screen reader cannot draw, and a signing flow whose primary gesture is a mouse
  drag excludes them from agreeing to a contract. The consent notice says both paths carry the
  same weight, which is true: the mark is not what makes the signature.
- The typed face is a system stack. A cursive webfont would be either a third-party origin
  (forbidden) or a bundled asset pretending a keyboard produced handwriting.
- Save state is announced with `aria-live="polite"`, so a screen reader hears that changes were
  saved without the focus moving.
- Without JavaScript the page says so and says nothing has been signed. There is no useful
  no-script form of overlaying fields on a rendered PDF, and a partial one that collected a
  signature without showing the document would be worse than none.

### Reading the agreement without seeing it

The document canvas is `aria-hidden`: it is a raster and conveys nothing to a screen reader.
The reading path is built beside it, on the signing page itself, from the same
session-authenticated document stream the canvas is drawn from. No second copy is produced,
stored or served, so there is nothing extra to authorise and nothing that could differ from the
pages the signer is shown.

Each page is a region named "Page *n* of *m*" (for a document set, the document's title and its
own page and document numbers), holding, in this order:

1. **The page's text.** PDF.js's text layer (`TextLayer`, in `pdfjs.ts`) lays the page's text
   over the canvas as transparent spans, each placed and scaled onto the glyph the canvas drew.
   A screen reader reads it, and anybody can select and copy it. It is laid out at the canvas's
   CSS size and laid out again whenever the canvas is redrawn (a resize, a retried page), so it
   stays on the glyphs at any width and any device pixel ratio; a page with a `/Rotate` is
   turned with the canvas. The layer's stylesheet is in `resources/css/app.css`, adapted from
   PDF.js's own.
2. **The page's fields**, as a list in reading order: top to bottom, then left to right. Every
   field is announced with its label, whose it is, and its current value, from the same values
   the boxes draw: "Effective date, Example Counterparty's field: 2026-03-01". That covers what
   the sender prefilled, what another party has saved, the date the service records at
   signing, and what this signer has entered. The signer's own fields are real `<button>`s,
   named the same way, that move focus to the matching labelled input below; everybody else's
   are text. A drawn or typed signature is announced as "signature added".

What remains, stated plainly:

- **A page with no text has no text layer.** A scanned page, or text drawn as an image, gives
  PDF.js nothing to extract. The page says so beneath it ("No text could be read from this
  page…") and tells the signer to ask the sender for a copy they can read. The service does not
  run OCR.
- **Reading order is the order the PDF draws its text in**, as PDF.js extracts it. Tagged-PDF
  structure (headings, lists, table cells, a declared logical order) is not used, so a
  multi-column or unusually generated document can read out of order, and a table reads as runs
  of text. Content the PDF marks as an artifact (running headers, page numbers) is hidden from a
  screen reader, as in PDF.js's own viewer.
- **Field values follow the page's text rather than sitting inside it.** A value is announced
  with its label after the page's text, not at the point in a sentence where its box sits.
- **The text layer is a reading aid, not a gate.** Assent waits for every page to be
  *displayed*, as described under [Saving values](#saving-values-and-what-the-page-may-offer-to-sign);
  a page whose text cannot be extracted is still a page the signer has been shown, so it does
  not hold assent back.


## Configuration

```
ESIGN_SIGNING_INVITATION_TTL_HOURS=168
ESIGN_SIGNING_SESSION_TTL_MINUTES=120
ESIGN_SIGNING_REQUIRE_OTP=false
ESIGN_SIGNING_OTP_TTL_MINUTES=10
ESIGN_SIGNING_OTP_MAX_ATTEMPTS=5
ESIGN_SIGNING_OTP_PER_ADDRESS_PER_HOUR=5
ESIGN_SIGNING_OTP_PER_IP_PER_HOUR=20
ESIGN_SIGNING_OTP_VERIFY_PER_IP_PER_HOUR=30
ESIGN_SIGNING_OTP_REVERIFY_PER_IP_PER_HOUR=20
ESIGN_SIGNING_OTP_REVERIFY_PER_RECIPIENT_PER_HOUR=3
ESIGN_SIGNING_OTP_REVERIFY_COOLDOWN_SECONDS=60
ESIGN_SIGNING_START_PER_IP_PER_HOUR=30
ESIGN_SIGNING_LEGACY_SHOW_PER_IP_PER_HOUR=60
ESIGN_SIGNING_MAX_SIGNATURE_IMAGE_BYTES=204800
ESIGN_SIGNING_MAX_SIGNATURE_IMAGE_WIDTH=2000
ESIGN_SIGNING_MAX_SIGNATURE_IMAGE_HEIGHT=800
ESIGN_SIGNING_RETURN_URL_ALLOWLIST=
```

`KeyedDigest` derives its key from `APP_KEY`. Rotating `APP_KEY` invalidates every session
digest and every outstanding OTP, which is correct — they are corroboration for live sessions
and ten-minute codes, not records that have to outlive a key rotation. Everything that must
survive one (the attestation chain, the material digest) uses an unkeyed hash of high-entropy
input instead.


## Formerly deferred, now landed

| Was | Now |
|---|---|
| **#36 delivery binding** | `App\Domain\Delivery\Events\SigningUrlMinter` is bound to `InvitationSigningUrlMinter`, which returns what `InvitationIssuer::issue()` mints: an absolute, credential-bearing URL with no query string, one per invitation ([`docs/delivery/mail.md`](../delivery/mail.md)). |
| **Reminders** | `ReminderScheduler` sends `MailKind::Reminder` with the same single link as the invitation, **minted fresh** through `SigningUrlMinter`, because the one-shot credential behind the original invitation may have been used, rotated or expired since. An old invitation in a mailbox can stop working once a reminder is sent; that is correct, and worth saying to a confused signer. |
| **#28 finalization** | The confirmation page's promise of a sealed copy is kept by `EnvelopeFinalizer` ([`docs/evidence/finalization.md`](../evidence/finalization.md)): produced, validated, durably stored and published before any completion event. |

## One-time-code evidence

When a deployment or envelope requires a code (issue #166), the verification is recorded where
a reviewer looks for it, at three points:

1. **At verification.** The audit row `signing.otp.verified` has the challenge as its subject and
   carries `channel: "email"`, `otp_challenge` (the challenge's public id), `envelope` and
   `recipient`. The code itself never reaches the audit trail.
2. **At session start.** The session records `otp_challenge_ref`, and `signing.session.started`
   names the same `otp_challenge`. This holds for every way in: the landing page's code, the
   compatibility resolver's, and a spent link's re-verification. `SigningSessionManager::start()` refuses to write a `link+otp`
   session that cites no verified code of the same recipient, and a `link` session that cites
   one, so the evidence cannot claim a code it cannot name.
3. **At acceptance.** The attestation copies the session's `otp_challenge_ref`. The finalization
   input carries it as `otp_challenge` on each acceptance, so it appears in the evidence
   document's `attestation_chain` and as a `one-time code (email)` line under that party on the
   completion report.

A code shows continued access to the mailbox the invitation went to. It is not a second factor
and is not graded as one (`docs/assurance.md`).


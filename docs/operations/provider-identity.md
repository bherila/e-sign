# Provider identity enforcement

Lets the identity provider end access here. With enforcement on, once the provider has disabled,
deleted, reset or restored that person, or removed their grant to this application, an
administrator's browser session ends at its next request, and so does every OAuth access and
refresh token their agents hold for the REST API (`/api/v1`) and the MCP endpoint
(`/api/v1/mcp`), instead of lasting until the session or token expires. The mechanism is `bherila/auth-laravel`'s provider session verification (its
`docs/provider-session-verification.md` and `docs/provider-identity-cutover.md`); this page is
what it covers in eSign, and how an operator turns it on and locks it.

**It is off by default, and nothing changes until an operator turns it on.** Shipping the wiring
changed no behaviour: with `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=false` and no recorded
cutover, the middleware passes every request through and sign-in admits exactly who it admitted
before.

It applies to **SSO mode only**. It needs the identity provider's identity-status endpoint
(`POST /api/reconciliation/identity-status`, authenticated with this application's OAuth client
credential) and the OAuth client settings in `.env`.

## What it does

| Where | With enforcement on |
|---|---|
| SSO callback (`OAuthLoginController`) | Records the provider credential generation the login was made under (also while off, so turning it on later ends nothing). A login the provider cannot verify (an older provider that reports no generation, or the status client unconfigured) is undone and answered 503 with `Retry-After`, audited as `Provider session unverified` |
| Every session-authenticated person route (`provider-session` middleware) | Asks the provider at most once per person a minute (an answer is fresh for strictly less than 60 seconds and shared across that person's sessions and agent tokens), and freshly on every write (non-GET). An ended identity is signed out: session invalidated, CSRF token rotated, a redirect to `/login` (or JSON 401 `Your sign-in has ended. Sign in again.`). An unavailable provider answers a retryable 503 and keeps the session |
| Sign-out (`logout` in both modes) | Never checked, so a person can always sign out, even during a provider outage |
| Local credentials (package password reset/change/confirm, passkeys, two-factor) | Refused for an account bound to the provider (`EsignLocalCredentialPolicy`). Unbound accounts keep theirs |
| Unbound accounts (standalone local administrators) | Unaffected: they have no provider identity to check |
| Agent OAuth consent (`/oauth/authorize`) | Issuing a code is a privileged act: the approving session is checked freshly, and the code is stamped with the person's provider subject, the session's login generation and its recovery epoch. A bound person without a verified session is not issued one |
| Agent OAuth bearer reads (`GET` on `/api/v1`, and every `/api/v1/mcp` message) | The token's stamp is compared with the provider's answer on every request, through the shared observation (see below), so a disable, reset, restore or ungrant ends the token within 60 seconds. A different subject, a missing stamp, or a local binding that changed is refused at once |
| Agent OAuth bearer writes (any other method on `/api/v1`, including the in-process REST call an MCP write tool makes) | Checked **freshly** on every write, never from the shared observation (`AuthenticateApiCaller` → `ProviderIdentityTokens::verifyUser(..., fresh: true)`), as a session's writes are |
| Agent OAuth refresh (`POST /oauth/token`, `grant_type=refresh_token`) | Checked freshly. An ended identity gets `invalid_grant`; an unavailable provider a `503` before anything is consumed, so the same refresh token works once the provider answers |

Name and email are refreshed only at sign-in, from the login response; a status check never
changes them.

### How the provider is asked

One request shape for every credential: `POST /api/reconciliation/identity-status` with one
subject, authenticated by this application's static OAuth client. The answer is *inactive* (the
person is disabled or deleted, or has no grant to this client), or *active* with the person's
current `credential_version` (raised by a credential reset) and, from a provider that keeps one,
`recovery_epoch` (raised when the provider is restored from a backup). A credential is refused
when the answer is inactive, or when the generation or epoch it was established under is not
the current one; a newer generation is never adopted by an older session or token.

The answer is shared by every session and token of the person, in the cache store below, for
strictly less than 60 seconds. Reads rely on it; writes, refreshes and consent ask again. Outages
are never cached: once no fresh answer exists, protected work is refused with a retryable `503`
(`Retry-After: 30`), the session or token is kept, and nothing is revoked.

### Agent OAuth tokens

What is checked, for an agent's access token, in order (`AuthenticateApiCaller`):

1. Passport verifies signature, expiry and revocation; the auth package checks the audience
   against the route's resource, then the token's provider stamp against the binding and the
   shared answer (`ResourceAccessTokenRepository`, `ProviderIdentityTokens`).
2. eSign refuses a disabled local account, a workspace the person has left, a person whose agent
   permissions no longer allow connecting, and a connection disconnected on the **Connected
   agents** page (`AgentConnections`). These are local and need no answer from the provider: a
   disconnected token is refused even during a provider outage.
3. On a write to the REST API, the provider is asked again, freshly.

An outage reaches an agent as a fail-closed, retryable refusal: `503` with `Retry-After: 30` and
`error.code` `identity_provider_unavailable` (`details.retryable: true`) on the REST API and the
MCP endpoint ([native-v1.md](../api/native-v1.md)); the same error inside the tool result when
an MCP write tool asks afresh; and `503` `temporarily_unavailable` at the token endpoint.

What is **not** enforced, and is deliberately left so:

- **Reads may run on an answer up to 60 seconds old.** A token whose person was ended within the
  last minute can still read until the shared answer goes stale; it cannot write.
- **An ungrant is not told apart from a disable.** The provider reports a person with no grant to
  this client as inactive, and that is all this application sees. Removing a grant therefore ends
  every session and token of that person here, which is the intent.
- **With enforcement off** (the default), none of the provider checks above run. Codes and tokens
  are still stamped when the approving session has a baseline, so turning enforcement on later
  keeps them; tokens issued with no stamp are refused once it is on, and their agents connect again.
- **Service credentials** are not a person and are never checked against the provider.

## Credential inventory

Every way a request is authenticated or authorized as a person or principal, and what
enforcement does to it.

| Credential | Represents | Provider-bound? | Treatment |
|---|---|---|---|
| Browser session from the SSO callback (`/auth/callback`, `OAuthLoginController`) | An administrator (workspace owner, admin, sender, auditor) | Yes: an `identity_bindings` row, `(issuer, subject)` | **Covered.** Baseline recorded at sign-in; `provider-session` on `routes/web.php` (dashboard), `routes/documents.php`, `routes/members.php` (members page, accept/redeem invitation), `routes/templates.php`, `routes/editor.php`, and the package's own `auth` routes (passkey management, change/confirm password, audit log) through `bherila-auth.routes.middleware` |
| Browser session from the standalone password form (`POST /login`, `LocalLoginController`) | A local administrator | No. The form excludes every account that has an identity binding, whatever enforcement says | **Not applicable**: unbound. Unchanged |
| Browser session from the package's password reset, passkey sign-in or two-factor sign-in | Whoever holds the local credential | Can be, if a bound account acquired one | **App policy**: refused for bound accounts while enforcement is on (`EsignLocalCredentialPolicy`); `BHERILA_AUTH_LOCAL_CREDENTIALS_PROVIDER_BOUND=refuse` refuses them with enforcement off too. A bound session that somehow exists without a baseline is signed out by the middleware |
| Remember-me cookie | The account it was issued to | eSign's own controllers never set one; only the package's passkey and two-factor paths can | A bound account cannot reach those paths under enforcement; a session revived from a cookie has no baseline and is signed out by the middleware. Unbound: unaffected |
| Workspace invitation link (`/invitations/{token}`, emailed) | Nobody: the token moves to an encrypted cookie; accepting needs a signed-in session | n/a | The link route has no session and is not checked. **Accepting** (`/invitations/accept`) is behind `auth` + `provider-session`: covered |
| Guest signing invitation (`/sign/{envelope}/{token}`, emailed) and signing session (`esign_signing` cookie) | A recipient of one envelope, proven by the token and, where required, a mailed one-time code | No. Recipients are not provider identities | **Not applicable.** `routes/signing.php` never carries `provider-session`, even when an administrator's browser opens a link |
| Legacy recipient resolver (`/signing/{recipient}`) | Nobody until mailbox verification starts a signing session | No | **Not applicable** |
| Embedded signing (the same signing pages in a popup, `esign.signing.embed_origins`) | The recipient, as above | No | **Not applicable** |
| Service credentials (`esk_…`, `service-credential` on `/api/v1/*` and the Firma facade) | A workspace integration, not a person. Issued by an operator command, scoped, revocable | No | **Not applicable**: a machine principal with its own expiry and revocation (`docs/operations/service-credentials.md`). Not affected by any person's provider status |
| Signed facade URLs (`signed` download and large-upload routes) | One document of one signing request, for a limited time | No | **Not applicable**: capability URLs minted for a service credential's consumer |
| Mail provider webhooks (`/webhooks/mail/brevo`, `/webhooks/mail/ses`) | The mail provider | No | **Not applicable**: shared token / SNS signature, no session |
| Outbound webhooks (`DeliverWebhook`) | eSign, to an integrator | No | **Not applicable** |
| Delegated access (`POST /application-access`) | The identity provider, acting for one of its signed-in administrators | The actor is matched through its identity binding | **Not covered by the middleware**, by design: no session exists. Each request is a provider-signed, single-use, 60-second assertion naming the actor, so the provider is the party deciding the actor is live; the adapter still refuses a disabled local account (`docs/operations/delegated-access.md`) |
| Health readiness (`/health/ready`) | A monitor holding `ESIGN_HEALTH_TOKEN` | No | **Not applicable** |
| Queued jobs (`FinalizeEnvelope`, `ScheduleEnvelopeMail`, `DispatchOutboxEvent`, `DeliverWebhook`, `AttestSealReadiness`) | Nobody: they carry an envelope or row id and finish work a request already decided | No | **Not applicable**: no job acts with a person's authority |
| Artisan commands (`esign:create-user`, `esign:bootstrap-owner`, service-credential commands) | The operator with shell access | n/a | **Not applicable** |
| Agent OAuth credentials (Passport authorization codes, access tokens and refresh tokens; `/oauth/*`, and a bearer token on the REST API `/api/v1` and the MCP endpoint `/api/v1/mcp`), wherever the OAuth signing keys are configured ([agent-oauth.md](agent-oauth.md)) | One person, through an agent, in one workspace they chose at consent | Yes: the person who consented | **Covered** by the auth package (`ProviderIdentityTokens`) and eSign (`AuthenticateApiCaller`), see [Agent OAuth tokens](#agent-oauth-tokens). Every code and token is stamped at consent with the provider subject, credential generation and recovery epoch of the browser session that approved it, and a token minted from a code or refresh token inherits that stamp rather than a fresh one. With enforcement on, a stamp that is missing, names another subject, or no longer matches the provider's answer refuses the credential: an authorization code at exchange, an access token on each read (against the shared answer, as a session is) and freshly on each REST write, a refresh token at renewal against a fresh answer. An unavailable provider is a retryable `503`, and leaves the refresh token unconsumed. Independently of the provider, eSign refuses a disabled local account, a person no longer in the token's workspace or no longer allowed to connect agents, and a disconnected connection (`AuthenticateApiCaller`, `AgentConnections`) |

Two things enforcement does not do, and nothing here claims it does:

- **Disabling a local account** (`users.disabled_at`) refuses new sign-ins through
  `EsignUserPolicy`. It does not end an existing session; the provider ending the identity does,
  once enforcement is on.
- **Deleting an `identity_bindings` row** makes the account unbound. Unbound accounts are left to
  the login policy, so it does not end a session either. Disable the person at the provider
  instead.

## Bindings

The package's default resolver reads `oauth_provider` / `oauth_subject` columns on `users`, which
eSign does not have. `App\Domain\Identity\Auth\IdentityBindingResolver`, bound in
`AppServiceProvider`, reads `identity_bindings` instead:

- no binding: unbound (null), left to the login policy;
- exactly one binding whose issuer is `OAUTH_PROVIDER`: that binding;
- a binding under another issuer, more than one binding, or an empty subject: a broken binding,
  which signs the session out rather than being treated as unbound. Changing `OAUTH_PROVIDER` on
  a live installation therefore signs every bound administrator out under enforcement, and the
  next SSO sign-in resolves to a new account (only a merge at the provider moves a
  binding, below).

### Accounts merged at the provider

When two provider accounts of one person are merged there, one subject stops signing in. Their
binding here moves to the subject they use now: at their next sign-in, or by
`esign:identity:consume-merges` (every five minutes, SSO mode only), whichever is first. The user,
memberships and history are unchanged, and the audit trail records `identity.binding_moved`.
Agents connected before the merge have to be connected again.

If the person has a user here under **both** subjects, neither is changed. The command logs both
binding ids, exits non-zero and tries again at each run until an operator settles it. Sign-in with
the current subject keeps working.

## Cache store

Status observations are shared by every session of a person, in the cache store named by
`BHERILA_AUTH_PROVIDER_IDENTITY_CACHE_STORE` (empty: `CACHE_STORE`). It must be shared by every
web worker and must support locks. Every supported deployment sets `CACHE_STORE=database` (the
Docker environment contract and the cPanel `.env`), which is shared by construction, so leave the
variable empty. Never use `array`, or `file` behind more than one web host: workers would ask the
provider separately and a late, older answer could stand for a newer disable.

## Turning it on

1. **Deploy this release.** It carries the cutover migration
   (`2026_11_18_000000_create_provider_identity_cutover_table`) and starts recording sign-in
   baselines. Sessions started before it have no baseline; they are asked to sign in once when
   enforcement turns on. That is harmless, but it can be avoided by waiting until those sessions
   have ended (`SESSION_LIFETIME`, 120 minutes by default, is an idle timeout, so a session in
   continuous use can outlast it).
2. **Confirm the provider side.** The identity provider must serve the identity-status endpoint
   for this application's static OAuth client, and its login identity response must include
   `credential_version`. Without it every sign-in fails 503 under enforcement. Check that
   `OAUTH_PROVIDER`, `OAUTH_PROVIDER_URL` (HTTPS), `OAUTH_CLIENT_ID` and `OAUTH_CLIENT_SECRET` are
   set.
3. **Enable:** set `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true` and deploy (or, on cPanel, edit
   `.env` and rebuild the configuration cache).
4. **Verify in production**, with a test account at the provider:
   - sign in, use the dashboard and a document page;
   - disable the account at the provider: within a minute (at once on any write) the session
     is signed out here;
   - re-enable it and reset its password at the provider: the old session is signed out;
   - remove its grant to eSign at the provider: the session is signed out and a new sign-in is
     refused;
   - if agents are in use, connect a test agent first: after each of the provider changes above,
     its next write (and, within a minute, its next read) is refused `401`, and its refresh is
     refused `invalid_grant`;
   - confirm a guest signing link and a service-credential API call still work, and that signing
     out works.

   To back out at this stage, set the variable to `false` again: before step 5 it is an ordinary
   switch.
5. **Record the cutover**, once, on the production host:

   ```bash
   php artisan bherila-auth:provider-identity-cutover record
   ```

   It refuses unless the table exists, the setting is on and the OAuth client is configured. From
   then on enforcement stays on even if the setting is later false (a stale `.env`, a restored
   configuration). Confirm with `php artisan bherila-auth:provider-identity-cutover` (status).
6. **Deploys check it.** Every deploy path runs
   `php artisan bherila-auth:provider-identity-cutover check` after migrations and before the
   release serves traffic. It passes while no cutover is recorded. Once one is, it fails when the
   setting is off or the OAuth client is incomplete, because that release would answer every
   protected request and every sign-in with a 503:

   | Deploy path | Where the check runs |
   |---|---|
   | GitHub deployment (`.github/workflows/deploy.yml`) | `scripts/deploy/verify-candidate.sh`, the shared action's `post-deploy-script`: after the candidate's migrations, before it is selected. A failure keeps the previous release |
   | Docker (`docker-compose.prod.example.yml`) | The `esign-migrate` release job runs the image's `release` role: `migrate --force`, then `check`. A failure stops the pipeline before step 4 of `deploy-docker.md` restarts anything |
   | Manual cPanel or release-bundle install (`cpanel.md`, `scripts/release/INSTALL.md`) | By hand, right after `php artisan migrate --force` |

## Failure modes

| Situation | Result |
|---|---|
| Provider status endpoint down or slow | Retryable 503 on protected pages and on sign-in; sessions are kept. Agent tokens keep reading on a shared answer under 60 seconds old, then get the same 503 (REST: `identity_provider_unavailable`); writes and refreshes get it at once, and no token is revoked or consumed. Not a reason to withdraw |
| Shared cache store failing | The same 503: an unreadable store never authorizes a request |
| Cutover recorded, setting off | Enforcement stays on; the deploy check fails |
| Cutover recorded, OAuth client incomplete | Every protected request and sign-in is 503; the deploy check fails |
| Database restored from before the cutover | The record is gone with it: run `record` again |

## Withdrawing

Only to leave the identity provider on purpose (for example, moving the installation to
standalone mode), never for an outage:

1. Make sure administrators have another way to sign in (`esign:create-user`,
   `docs/operations/bootstrap.md`).
2. `php artisan bherila-auth:provider-identity-cutover withdraw` and confirm.
3. Then set `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=false` and deploy.

## Code and tests

| | |
|---|---|
| Sign-in baseline | `app/Http/Controllers/Auth/OAuthLoginController.php` |
| Middleware alias | `provider-session` in `bootstrap/app.php`; package routes via `bherila-auth.routes.middleware` |
| Binding resolver | `app/Domain/Identity/Auth/IdentityBindingResolver.php` |
| Local-credential policy | `app/Domain/Identity/Auth/EsignLocalCredentialPolicy.php` |
| Configuration | `config/bherila-auth.php`, `provider_identity` |
| Agent OAuth bearer checks | `app/Http/Middleware/AuthenticateApiCaller.php` (fresh check on REST writes); the outage's REST error in `app/Domain/Integration/Native/ApiErrorMap.php` |
| Tests | `tests/Feature/Integration/OAuth/AgentOAuthProviderIdentityTest.php` (agent tokens: disable, ungrant, local disconnect, reset, restore, outage, fresh writes), `tests/Feature/Auth/ProviderIdentityEnforcementTest.php`, `ProviderIdentityLocalCredentialsTest.php`, `ProviderIdentityCutoverTest.php`, `ProviderSessionRouteCensusTest.php` (fails any `auth` route without `provider-session`), `tests/Unit/Identity/ProviderIdentityEnforcementCensusTest.php` (application code asks `ProviderIdentityEnforcement::enabled()`, never the setting) |

## Auth package v0.32.2 adoption

Written for v0.32.2; `composer.lock` now pins v0.32.9, and everything below still applies. Existing cutover, remembered-login and recovery-epoch
migrations remain required. The additive `2026_11_27_000000_add_recipient_hash_to_two_factor_attempts`
migration records the destination of newly mailed local challenges; legacy rows
stay nullable and cannot prove a destination. Apply it through the normal reviewed
deployment migration step. Never infer verification from a later user lookup.

The existing custom callback already uses the native `emailVerifiedNative` proof
when strict verification is configured, and delegates provider session establishment
to the package so recovery epochs are retained. No identity binding, workspace role,
issuer, authentication mode or enforcement activation changes in this update.
The v0.32.2 related-origin passkey capability remains opt-in with an empty list;
adding trust for another origin needs a separate reviewed configuration change.

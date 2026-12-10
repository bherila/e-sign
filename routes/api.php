<?php

declare(strict_types=1);

use App\Domain\Integration\Native\ArtifactLocator;
use App\Http\Controllers\Api\V1\ContractController;
use App\Http\Controllers\Api\V1\ContractImportController;
use App\Http\Controllers\Api\V1\EnvelopeArtifactController;
use App\Http\Controllers\Api\V1\EnvelopeController;
use App\Http\Controllers\Api\V1\EnvelopeEventController;
use App\Http\Controllers\Api\V1\EnvelopeValueController;
use App\Http\Controllers\Api\V1\McpController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\SignedDownloadController;
use App\Http\Controllers\Api\V1\TemplateController;
use App\Http\Controllers\Api\V1\UnknownEndpointController;
use App\Http\Controllers\Api\V1\WebhookEndpointController;
use App\Http\Middleware\Api\ApiErrorBoundary;
use App\Http\Middleware\Api\ApiIdempotency;
use App\Http\Middleware\Api\AssignRequestId;
use App\Http\Middleware\Api\EnsureAgentMaySend;
use App\Http\Middleware\Api\EnsureMcpEnabled;
use App\Http\Middleware\Api\EnsureWorkspaceMcpEnabled;
use App\Http\Middleware\Api\LogAgentRequest;
use App\Http\Middleware\Api\RequireScopeForField;
use Bherila\McpLaravelBridge\Http\McpHttpSecurityMiddleware;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Two HTTP surfaces are mounted here, both backed by the same domain services
| (docs/ARCHITECTURE.md):
|
|   /api/v1                            native API (issue #32, below)
|   /functions/v1/signing-request-api  Firma-compatible facade (profile firma-compat-v1)
|
| Only the first of them is declared *in this file*. The facade lives in
| routes/compat-firma.php and is loaded by App\Providers\IntegrationServiceProvider,
| because bootstrap/app.php hands this file to `Route::middleware('api')->prefix('api')`
| and the facade's base path is fixed by somebody else's published contract — a
| `require` here would mount it at /api/functions/v1/signing-request-api, which is
| not an address any consumer of that contract calls. Read routes/compat-firma.php
| and docs/api/firma-compat-v1.md for that surface; it shares every domain service
| with the routes below and no signing rule with either.
|
|--------------------------------------------------------------------------
| The native API
|--------------------------------------------------------------------------
|
| Read docs/api/native-v1.md for the contract this file implements. Four things
| about it are decided here, in the route definitions, rather than anywhere else:
|
| 1. **Who the caller is.** `api-caller` authenticates either a service
|    principal from its API key, in either the raw or the Bearer syntax
|    (docs/operations/service-credentials.md), or an agent holding a person's
|    OAuth access token for one workspace (issue #242, docs/api/native-v1.md
|    "Authentication"). `ExpectOAuthResource:rest` before it names this
|    surface's audience, so a token issued for the MCP endpoint is refused here.
|    There is no session on this surface; an OAuth caller's person and their
|    membership are re-read on every request.
|
| 2. **What it may do.** `require-scope` names the scope beside the route that
|    needs it, so an endpoint's authority is readable here instead of inside a
|    controller. Nothing is implied by anything else: `envelopes:write` does not
|    grant `envelopes:read`, and a route that reads and writes names both.
|
| 3. **Which tenant it sees.** Nowhere in this file is there a workspace
|    parameter, and no request body carries one. The credential's workspace (for
|    an OAuth token, the one its person chose when they consented) is the tenant
|    for every lookup, and every lookup is constrained by it *before*
|    the identifier from the URL is used (docs/HANDOFF.md section 10). That is
|    why another tenant's id is a 404 here and never a 403.
|
| 4. **What a failure looks like.** `ApiErrorBoundary` is the outermost
|    middleware but for `AssignRequestId` (the request id, and `X-Request-Id` on
|    the way out) and `LogAgentRequest` (one line per OAuth caller's request,
|    outside the boundary so it logs the status the caller got), so every error — including the 401 and 403 raised by the shared
|    credential middleware — leaves as `{"error": {"code", "message", "details"}}`
|    with a stable machine code. It is a middleware rather than a change to
|    bootstrap/app.php's handler because the facade owes different error bodies
|    on its own routes and must not inherit these.
|
| `ApiIdempotency` sits inside authentication, because an `Idempotency-Key` is
| scoped to the caller that presented it, and inside every scope check the route
| names, because a replay hands back what the first call returned (a webhook
| secret, say) and must only reach a caller that may make the call *now*: a key's
| owner outlives a role change or a narrower grant. So it is listed after
| `require-scope` on each group with a mutating route, and after any check of a
| scope the body calls for (`RequireScopeForField`), never on the outer group.
| tests/Feature/Integration/Native/IdempotencyReplayAuthorizationTest.php fails a
| mutating route without it or with an authorization check after it. It is
| honoured on every mutating method and ignored on GET, which is already idempotent.
|
| Identifiers in URLs are public ULIDs. Constraining them keeps a malformed id a
| 404 at the router instead of a database query, and keeps autoincrement ids off
| this surface entirely.
|
*/

/*
|--------------------------------------------------------------------------
| The MCP endpoint (issue #240, docs/api/mcp-v1.md)
|--------------------------------------------------------------------------
|
| An MCP server over the routes below: every tool is one of their GET operations, run
| in-process with the caller's own credential: a service credential, or a person's OAuth token
| (issue #242) bound to this endpoint's own audience. Declared before the native API's group so
| that its own order of middleware holds rather than that group's:
|
|   AssignRequestId            the request id on every line it logs and in `X-Request-Id`,
|                              first so every answer carries it; a tool's in-process REST
|                              request keeps it. Also a global middleware (bootstrap/app.php),
|                              for answers given before any route runs (413, 405)
|   EnsureMcpEnabled           the kill switch, first, so a switched-off endpoint is a 404 like
|                              any address that does not exist
|   McpHttpSecurityMiddleware  the bridge's HTTP edge: exact Host, allow-listed browser Origin,
|                              bounded body, no JSON-RPC batch, private no-store on every
|                              response including the refusals after it. Outside the error
|                              boundary so its JSON-RPC refusal keeps its shape
|   ApiErrorBoundary           so a 401 or 403 below reads like the native API's
|   ExpectOAuthResource:mcp    this endpoint's OAuth audience: a token for the REST API is
|                              refused here, and a 401 names this endpoint's resource metadata
|   api-caller                 the same middleware, and so the same failure throttling, as REST
|   EnsureWorkspaceMcpEnabled  the workspace's own switch ("MCP access", issue #243): off, its
|                              callers get the same 404 as a switched-off endpoint
|   require-scope:mcp:use      admission to the endpoint; each tool also needs its own scope
|
| GET and DELETE reach the SDK, which answers 405: the server keeps no session, so there is no
| stream to open and none to close. OPTIONS is the browser preflight and is answered by the
| edge alone.
|
*/

Route::prefix('v1')
    ->name('api.v1.mcp')
    ->group(function (): void {
        Route::match(['GET', 'POST', 'DELETE'], '/mcp', McpController::class)
            ->middleware([
                AssignRequestId::class,
                EnsureMcpEnabled::class,
                McpHttpSecurityMiddleware::class,
                ApiErrorBoundary::class,
                ExpectOAuthResource::class.':mcp',
                'api-caller',
                EnsureWorkspaceMcpEnabled::class,
                'require-scope:mcp:use',
            ]);

        Route::options('/mcp', McpController::class)
            ->middleware([EnsureMcpEnabled::class, McpHttpSecurityMiddleware::class])
            ->name('.preflight');
    });

Route::prefix('v1')
    ->name('api.v1.')
    ->middleware([AssignRequestId::class, LogAgentRequest::class, ApiErrorBoundary::class])
    ->group(function (): void {

        /*
         * The contract itself, unauthenticated.
         *
         * A client needs to read the document before it has a credential, and there is
         * nothing in it that is not already public in this repository. Serving it behind
         * authentication would mean an integrator cannot generate a client until after an
         * operator has issued them a key.
         */
        Route::get('/openapi.json', OpenApiController::class)->name('openapi');

        /*
         * Upload-first import, step two: the raw bytes, PUT to the `upload_url` that
         * `POST /contracts/import/uploads` returned.
         *
         * Outside the authenticated group, like the facade's large-upload PUT: the URL is the
         * capability, signed and expiring, and names one upload and nothing else. The bytes still
         * stream through this application and nothing is presigned (docs/BLOB_STORAGE.md rule 1).
         * The upload's own declared size, at most 50 MB, is enforced while the body is read.
         */
        Route::put('/contracts/import/uploads/{upload}', [ContractImportController::class, 'putUpload'])
            ->middleware('signed')
            ->whereUlid('upload')
            // A contract with App\Domain\Contracts\Import\ImportedDocuments::CONTENT_ROUTE.
            ->name('contracts.import.uploads.content');

        /*
         * The bytes behind a link `GET /envelopes/{envelope}/download-links` issued. Outside the
         * authenticated group for the same reason as the upload PUT above: the link is the
         * capability, signed, expiring after fifteen minutes, and naming one file of one envelope
         * (App\Domain\Integration\Native\EnvelopeDownloadLinks). The bytes still stream through
         * this application and nothing is presigned (docs/BLOB_STORAGE.md rule 1).
         */
        Route::get('/downloads/{envelope}/{artifact}', SignedDownloadController::class)
            ->middleware('signed')
            ->whereUlid('envelope')
            ->where('artifact', ArtifactLocator::ID_PATTERN)
            // A contract with App\Domain\Integration\Native\EnvelopeDownloadLinks::ROUTE.
            ->name('downloads.show');

        // EnsureAgentMaySend: a person's agent whose agent permissions do not let it send is
        // refused send, cancel and resend with `403 agent_send_disabled` (issue #249). Like every
        // authorization check it runs before ApiIdempotency (listed last on each mutating group),
        // so a refusal is never stored or replayed.
        Route::middleware([ExpectOAuthResource::class.':rest', 'api-caller', EnsureAgentMaySend::class])->group(function (): void {

            // No scope. Every credential may ask what it is; requiring a resource scope to
            // answer "which workspace is this" would leave a webhooks-only credential unable
            // to verify its own configuration.
            Route::get('/me', [MeController::class, 'show'])->name('me');

            /*
             * Templates: read-only. Authoring means placing fields on a rendered PDF, which
             * is the workspace editor's job; `templates:write` is reserved for when that
             * lands rather than being granted by a route that does not exist.
             */
            Route::middleware('require-scope:templates:read')
                ->whereUlid('template')
                ->group(function (): void {
                    Route::get('/templates', [TemplateController::class, 'index'])->name('templates.index');
                    Route::get('/templates/{template}', [TemplateController::class, 'show'])->name('templates.show');
                });

            /*
             * Envelopes, split by scope rather than by resource: reading an agreement and
             * sending one are different authorities, and an integration that only polls
             * should not be able to cancel.
             */
            Route::prefix('envelopes')->name('envelopes.')->whereUlid('envelope')->group(function (): void {

                Route::middleware('require-scope:envelopes:read')->group(function (): void {
                    Route::get('/', [EnvelopeController::class, 'index'])->name('index');
                    Route::get('/{envelope}', [EnvelopeController::class, 'show'])->name('show');
                    Route::get('/{envelope}/recipients', [EnvelopeController::class, 'recipients'])->name('recipients');
                    Route::get('/{envelope}/values', [EnvelopeValueController::class, 'index'])->name('values');
                    Route::get('/{envelope}/events', [EnvelopeEventController::class, 'index'])->name('events');

                    Route::get('/{envelope}/artifacts', [EnvelopeArtifactController::class, 'index'])
                        ->name('artifacts.index');

                    // Short-lived signed links to the same files, for a caller that must hand a
                    // download to someone without this credential (an agent, through the MCP
                    // endpoint). Issued to the credential that could fetch the bytes itself.
                    Route::get('/{envelope}/download-links', [EnvelopeArtifactController::class, 'links'])
                        ->name('download-links');

                    // The whole evidence export as one archive, under `envelopes:read` like
                    // any other read of the agreement: it contains nothing a caller holding
                    // that scope cannot already fetch file by file, only assembled with the
                    // manifest that says what each digest covers (docs/HANDOFF.md section 8).
                    Route::get('/{envelope}/evidence-bundle', [EnvelopeArtifactController::class, 'bundle'])
                        ->name('evidence-bundle');

                    // The artifact id's shape belongs to whatever finalization records, so it
                    // is constrained to a safe character class rather than to a ULID this
                    // module does not own.
                    Route::get('/{envelope}/artifacts/{artifact}/download', [EnvelopeArtifactController::class, 'download'])
                        ->where('artifact', ArtifactLocator::ID_PATTERN)
                        ->name('artifacts.download');
                });

                Route::middleware('require-scope:envelopes:write')->group(function (): void {
                    // Sending against a contract writes to its history, so a body that names
                    // one needs `contracts:write` too: checked here, before the replay, rather
                    // than in the controller, which a replayed response never reaches.
                    Route::middleware([RequireScopeForField::class.':contract,contracts:write', ApiIdempotency::class])
                        ->group(function (): void {
                            Route::post('/', [EnvelopeController::class, 'store'])->name('store');
                            Route::patch('/{envelope}', [EnvelopeController::class, 'update'])->name('update');
                        });

                    Route::middleware(ApiIdempotency::class)->group(function (): void {
                        Route::post('/{envelope}/send', [EnvelopeController::class, 'send'])->name('send');
                        Route::post('/{envelope}/cancel', [EnvelopeController::class, 'cancel'])->name('cancel');
                        // The sender's "Resend invitation" (InvitationResender), for one recipient, with
                        // its rules: only the recipient being waited on, and not again inside the
                        // cooldown since their last invitation or reminder.
                        Route::post('/{envelope}/recipients/{recipient}/resend', [EnvelopeController::class, 'resendInvitation'])
                            ->whereUlid('recipient')
                            ->name('recipients.resend');
                    });
                });
            });

            /*
             * Contracts. A contract is created by an envelope completing or by an import, and its
             * status is derived and never writable. A scope of its own rather than `envelopes:read`:
             * an integration that tracks agreements in flight is not thereby entitled to the
             * workspace's contract register. Recording terms is `contracts:write`, which does not
             * imply `contracts:read`, like every other pair here.
             */
            Route::prefix('contracts')
                ->name('contracts.')
                ->whereUlid(['contract', 'instrument'])
                ->group(function (): void {
                    Route::middleware('require-scope:contracts:read')->group(function (): void {
                        Route::get('/', [ContractController::class, 'index'])->name('index');
                        Route::get('/{contract}', [ContractController::class, 'show'])->name('show');
                        Route::get('/{contract}/history', [ContractController::class, 'history'])->name('history');
                        Route::get('/{contract}/instruments/{instrument}/document', [ContractImportController::class, 'document'])
                            ->name('instruments.document');
                    });

                    Route::middleware(['require-scope:contracts:write', ApiIdempotency::class])->group(function (): void {
                        // Import: one document, a manifest of uploaded ones, and upload-first.
                        Route::post('/import', [ContractImportController::class, 'store'])->name('import');
                        Route::post('/import/manifests', [ContractImportController::class, 'manifest'])->name('import.manifests');
                        Route::post('/import/uploads', [ContractImportController::class, 'requestUpload'])->name('import.uploads');
                        Route::post('/{contract}/instruments/{instrument}/terms', [ContractController::class, 'setTerms'])
                            ->name('terms.store');
                        // Amendments, renewals and terminations: a notice nobody signed, and moving
                        // an instrument attached to the wrong contract. Sending an envelope against
                        // a contract is `contract` on POST /envelopes, with this scope as well.
                        Route::post('/{contract}/notices', [ContractController::class, 'recordNotice'])->name('notices.store');
                        Route::post('/{contract}/instruments/{instrument}/move', [ContractController::class, 'move'])
                            ->name('instruments.move');
                    });
                });

            /*
             * Webhook administration. A scope of its own, not implied by any envelope scope:
             * an integration that reads agreements has no business redirecting a workspace's
             * event stream.
             */
            Route::middleware(['require-scope:webhooks:manage', ApiIdempotency::class])
                ->prefix('webhooks/endpoints')
                ->name('webhooks.endpoints.')
                ->whereUlid('endpoint')
                ->group(function (): void {
                    Route::get('/', [WebhookEndpointController::class, 'index'])->name('index');
                    Route::post('/', [WebhookEndpointController::class, 'store'])->name('store');
                    Route::patch('/{endpoint}', [WebhookEndpointController::class, 'update'])->name('update');
                    Route::delete('/{endpoint}', [WebhookEndpointController::class, 'destroy'])->name('destroy');
                    Route::post('/{endpoint}/rotate-secret', [WebhookEndpointController::class, 'rotateSecret'])
                        ->name('rotate-secret');
                });
        });

        // Anything else under /api/v1, in this API's error shape rather than the global
        // handler's. See UnknownEndpointController for why it is not a closure.
        Route::fallback(UnknownEndpointController::class);
    });

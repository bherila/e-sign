<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ErrorCode;
use App\Domain\Integration\Native\IdempotencyOwner;
use App\Domain\Integration\Native\IdempotencyStore;
use App\Domain\Integration\Native\Models\IdempotencyKey;
use App\Domain\Integration\Observability\IdempotencyOutcome;
use App\Domain\Integration\Observability\RequestCorrelation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Honours `Idempotency-Key` on every mutating call.
 *
 * A network timeout is not evidence that a request did not happen. Without this header a
 * client that retries a `POST /envelopes` after a dropped connection sends the same
 * agreement to the same people twice, and there is no way to tell afterwards which of the
 * two the signer used. With it, the second call returns the first call's response, byte for
 * byte, including the envelope id.
 *
 * The header is optional and honoured whenever it is present. Making it mandatory would
 * break the first call every integrator writes; making it advisory and ignoring it would be
 * worse, because a client that sends one is entitled to assume it means something.
 *
 * Runs *inside* the authentication middleware, because a key is scoped to the caller that
 * presented it — a service credential, or an agent's OAuth grant ({@see IdempotencyOwner}):
 * see {@see IdempotencyKey} for why not to the workspace. It runs *inside* {@see ApiErrorBoundary} too, so a refusal raised here
 * gets the same error envelope as everything else.
 *
 * It also runs *inside* every authorization check on the route — `require-scope`, and
 * {@see RequireScopeForField} for a scope the body calls for — and so is listed in
 * routes/api.php after them, on each group with a mutating route, never on the outer group. A
 * replay answers the call being made now, and an agent's key outlives its person's role and the
 * scopes of the token that first used it, which is what lets a retry replay across a refresh. A
 * caller that may no longer make the call gets the refusal, never the stored response (which may
 * hold a webhook secret). A route must therefore not decide authorization in its controller.
 *
 * Only 2xx responses are recorded. {@see IdempotencyStore} explains why replaying a failure
 * would be worse than re-running it.
 *
 * What it did with each write is reported for the log lines ({@see IdempotencyOutcome}): on the
 * request's attributes under {@see self::OUTCOME_ATTRIBUTE}, for that request's own line, and on
 * {@see RequestCorrelation}, for the line of the MCP tool call that made it. Never the key.
 */
class ApiIdempotency
{
    /** The methods a key is honoured on. A GET is already idempotent by definition. */
    public const METHODS = ['POST', 'PATCH', 'PUT', 'DELETE'];

    /** The request attribute holding this request's {@see IdempotencyOutcome}. */
    public const OUTCOME_ATTRIBUTE = 'idempotency_outcome';

    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly CurrentPrincipal $principal,
        private readonly RequestCorrelation $correlation,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getMethod(), self::METHODS, true)) {
            return $next($request);
        }

        try {
            $key = $this->key($request);
        } catch (ApiException $exception) {
            $this->record($request, IdempotencyOutcome::Refused);

            throw $exception;
        }

        $owner = $this->owner();

        if ($key === null || $owner === null) {
            $this->record($request, IdempotencyOutcome::None);

            return $next($request);
        }

        $hash = IdempotencyStore::hashRequest(
            $request->getMethod(),
            $request->path(),
            (string) $request->getContent(),
            // Part of the request, and part of what the Form Requests on this surface
            // validate: `$request->all()` merges the query. Omitting it made two different
            // calls share a fingerprint (docs/security/review-2026-09.md finding A-3).
            (string) $request->getQueryString(),
        );

        try {
            $replay = $this->store->claim($owner, $key, $hash);
        } catch (ApiException $exception) {
            $this->record($request, IdempotencyOutcome::Refused);

            throw $exception;
        }

        if ($replay !== null) {
            $this->record($request, IdempotencyOutcome::Replayed);

            return response($replay->body, $replay->status, [
                'Content-Type' => 'application/json',
                // So a client can tell a replay from a fresh result without diffing bodies.
                ApiErrorBoundary::REPLAY_HEADER => 'true',
            ]);
        }

        $this->record($request, IdempotencyOutcome::First);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            // The request produced no response at all. Release the claim so the client's
            // retry is a real attempt rather than a permanent 409.
            $this->store->release($owner, $key);

            throw $exception;
        }

        $this->store->complete(
            $owner,
            $key,
            $response->getStatusCode(),
            (string) $response->getContent(),
        );

        return $response;
    }

    private function record(Request $request, IdempotencyOutcome $outcome): void
    {
        $request->attributes->set(self::OUTCOME_ATTRIBUTE, $outcome);
        $this->correlation->recordIdempotency($outcome);
    }

    private function owner(): ?IdempotencyOwner
    {
        $grant = $this->principal->agentGrant();

        if ($grant !== null) {
            return IdempotencyOwner::agent($grant);
        }

        $credential = $this->principal->credential();

        return $credential === null ? null : IdempotencyOwner::credential($credential);
    }

    /**
     * @throws ApiException When the header is present but not usable as a key.
     */
    private function key(Request $request): ?string
    {
        $key = trim((string) $request->header(IdempotencyStore::HEADER, ''));

        if ($key === '') {
            return null;
        }

        if (mb_strlen($key) > IdempotencyStore::MAX_KEY_LENGTH) {
            throw ApiException::of(
                ErrorCode::ValidationFailed,
                'The Idempotency-Key header may be at most '.IdempotencyStore::MAX_KEY_LENGTH.' characters.',
                ['fields' => ['Idempotency-Key' => ['The key is too long.']]],
            );
        }

        return $key;
    }
}

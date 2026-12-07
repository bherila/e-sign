<?php

declare(strict_types=1);

namespace App\Domain\Identity\Credentials;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ceiling on failed API authentications per client address, shared by every way of
 * authenticating to the API: a service credential and an OAuth access token spend the same
 * budget, so switching between them buys a guesser nothing.
 *
 * Nothing else on `/api/v1` limits anything: `bootstrap/app.php` never calls
 * `throttleApi()`, so the framework's `api` group carries no `throttle` middleware and no
 * route file adds one. Without this, an unauthenticated caller can spend a query and a
 * `Log::warning` line per request for as long as it likes
 * (docs/security/review-2026-09.md finding A-1).
 *
 * Counted on failures only, so a working integration's throughput never depends on it and the
 * ceiling can be low enough to be worth having. Deliberately not cleared on success: the
 * window is a minute, a correct client produces no failures at all, and a reset-on-success
 * rule would let anybody holding one valid credential clear the budget between guesses.
 */
final readonly class AuthFailureThrottle
{
    /** Window the failure ceiling is counted over. */
    public const FAILURE_WINDOW_SECONDS = 60;

    private const FAILURE_LIMITER_PREFIX = 'esign:api:auth-failure:';

    public function __construct(private RateLimiter $limiter) {}

    /** The 429 to answer with before any credential is looked at, or null to go on. */
    public function refusal(Request $request): ?JsonResponse
    {
        $max = $this->ceiling();

        if ($max === 0 || ! $this->limiter->tooManyAttempts($this->key($request), $max)) {
            return null;
        }

        $retryAfter = $this->limiter->availableIn($this->key($request));

        return response()->json([
            'message' => 'Too many failed authentication attempts. Try again shortly.',
            'error' => 'too_many_requests',
        ], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) $retryAfter]);
    }

    public function recordFailure(Request $request): void
    {
        if ($this->ceiling() > 0) {
            $this->limiter->hit($this->key($request), self::FAILURE_WINDOW_SECONDS);
        }
    }

    /** Hashed, because a cache store is shared infrastructure and an address is personal. */
    private function key(Request $request): string
    {
        return self::FAILURE_LIMITER_PREFIX.hash('sha256', (string) $request->ip());
    }

    private function ceiling(): int
    {
        return max(0, (int) config('esign.api.auth_failures_per_minute', 30));
    }
}

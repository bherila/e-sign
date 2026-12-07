<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Integration\Observability\RequestCorrelation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Give every request to `/api/v1` and the MCP endpoint an id, put it on the log lines written
 * while it runs, and answer it in `X-Request-Id`, so a client reporting a problem can name the
 * exact request and an operator can find every line it wrote.
 *
 * Registered twice, on purpose. As a global middleware, ahead of the size ceilings, it covers
 * what is answered before any route runs: an oversized MCP body (McpRequestSizeLimit) and a
 * method no route takes (the router's 405). There it acts only on `/api/v1` paths. It is also
 * outermost on both API route groups, because an MCP tool's in-process REST request is
 * dispatched through the router alone, not the global stack. That nested request is a new
 * Request object, passes through here again, and keeps the MCP request's id
 * ({@see RequestCorrelation::enter()}). The same Request object is never entered twice: the
 * route-level pass of a request the global pass already entered goes straight through. The id
 * is generated, never taken from the client.
 */
final readonly class AssignRequestId
{
    public function __construct(
        private RequestCorrelation $correlation,
    ) {}

    /** Set on a Request this middleware has entered, so its second pass goes straight through. */
    private const ENTERED = 'esign.request_id_entered';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get(self::ENTERED) === true || ! $request->is('api/v1', 'api/v1/*')) {
            return $next($request);
        }

        $request->attributes->set(self::ENTERED, true);
        $id = $this->correlation->enter();

        try {
            $response = $next($request);
        } finally {
            $this->correlation->leave();
        }

        $response->headers->set(RequestCorrelation::HEADER, $id);

        return $response;
    }
}

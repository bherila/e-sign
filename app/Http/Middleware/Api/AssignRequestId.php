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
 * Outermost on both route groups, so a refusal from any middleware after it carries the header
 * too. An MCP tool's in-process REST request passes through here again and keeps the MCP
 * request's id ({@see RequestCorrelation::enter()}); the id is generated, never taken from the
 * client.
 */
final readonly class AssignRequestId
{
    public function __construct(
        private RequestCorrelation $correlation,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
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

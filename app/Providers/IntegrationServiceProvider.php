<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Integration\Firma\FirmaErrorMap;
use App\Domain\Integration\Firma\FirmaProfile;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Domain\Integration\Mcp\ToolCallLimits;
use App\Domain\Integration\Native\ApiErrorMap;
use App\Domain\Integration\Native\ArtifactLocator;
use App\Domain\Integration\Native\Console\PruneIdempotencyKeysCommand;
use App\Domain\Integration\Native\FinalizedArtifactLocator;
use App\Domain\Integration\Native\OpenApiDocument;
use App\Domain\Integration\Observability\RequestCorrelation;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use Bherila\McpLaravelBridge\OpenApi\SchemaCatalog;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Throwable;

/**
 * Wires the Integration module: the native API's one port, the compatibility facade's routes,
 * the MCP endpoint's catalog and HTTP edge, and this module's one command.
 *
 * {@see ArtifactLocator} is bound to {@see FinalizedArtifactLocator}, the `artifacts` table.
 * It was bound to `NoArtifactsYetLocator` — which finds nothing, and so made every artifact
 * route say plainly that there was nothing to download rather than hand a caller an empty
 * PDF (AGENTS.md, "Fail closed") — until finalization landed. That was the whole purpose of
 * the seam: this one line is the change, and nothing in app/Http moved with it.
 * `NoArtifactsYetLocator` is kept, because a deployment with finalization switched off still
 * needs an honest answer and a test still needs the empty side of the seam.
 *
 * The console command is registered here rather than in bootstrap/app.php because Laravel's
 * auto-discovery only scans app/Console/Commands and never looks inside a domain module —
 * the same reason DeliveryServiceProvider registers its own.
 */
final class IntegrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ArtifactLocator::class, FinalizedArtifactLocator::class);

        $this->registerMcp();
    }

    /**
     * The MCP endpoint (docs/api/mcp-v1.md): the tool catalog, the OpenAPI document its output
     * schemas are read from, and the bridge's HTTP edge policy.
     *
     * The policy's closures are read per request, so configuration changes reach a long-lived
     * worker. The only Host accepted is the one in APP_URL: the bridge ignores forwarded host
     * headers, and so does this. When APP_URL names a port, the same host without it is accepted
     * too, because the production image cannot pass the port on: Debian's nginx sends PHP
     * `HTTP_HOST` as `$host`, which drops it, on purpose (the distribution's fastcgi_params calls
     * this a security workaround). The host name is what keeps a rebound DNS name out, and it is
     * still matched exactly.
     */
    private function registerMcp(): void
    {
        $this->app->singleton(SchemaCatalog::class, static fn (): SchemaCatalog => new SchemaCatalog(
            resource_path(OpenApiDocument::PATH),
        ));
        $this->app->singleton(McpToolCatalog::class);
        // Per request: it remembers the request's last limit refusal for the Retry-After header.
        $this->app->scoped(ToolCallLimits::class);
        // Per request, and shared with the in-process REST requests an MCP tool makes: the request
        // id and the idempotency outcome their log lines report.
        $this->app->scoped(RequestCorrelation::class);

        $this->app->singleton(McpHttpPolicy::class, static fn (): McpHttpPolicy => new McpHttpPolicy(
            allowedOrigins: static fn (): array => array_values((array) config('esign.mcp.allowed_origins', [])),
            allowedHosts: static function (): array {
                try {
                    $host = McpHttpPolicy::hostFromUrl((string) config('app.url'));
                } catch (InvalidArgumentException) {
                    // No usable APP_URL: no Host is accepted, so the endpoint refuses everything
                    // rather than trusting whatever Host a request names.
                    return [];
                }

                return preg_match('/\A(\[[^\]]+\]|[^:]+):\d+\z/', $host, $matches) === 1
                    ? [$host, $matches[1]]
                    : [$host];
            },
            maxRequestBodyBytes: max(1, (int) config('esign.mcp.max_request_bytes', 262_144)),
            maxResponseBodyBytes: max(1, (int) config('esign.mcp.max_response_bytes', 4_194_304)),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneIdempotencyKeysCommand::class,
            ]);
        }

        $this->mountFirmaFacade();
        $this->silenceExpectedRefusals();
    }

    /**
     * Mount the Firma-compatible facade at the application root.
     *
     * `routes/compat-firma.php` cannot be loaded from `routes/api.php`, which would otherwise
     * be its natural home: bootstrap/app.php hands that file to
     * `Route::middleware('api')->prefix('api')`, so a `require` there would mount the facade
     * at `/api/functions/v1/signing-request-api`. The base path is upstream's `servers[0]` and
     * is not ours to move — a consumer of the profile calls
     * `/functions/v1/signing-request-api` and nothing else.
     *
     * Loading it from a provider rather than from bootstrap/app.php's `then:` callback keeps
     * the whole surface — routes, middleware, services, error shape — inside the one module
     * that owns it, which is the same reason `routes/documents.php` declares its own stack
     * instead of inheriting one. Registration happens during `boot()`, so `route:cache` sees
     * these routes exactly like any other.
     */
    private function mountFirmaFacade(): void
    {
        Route::group([], base_path('routes/compat-firma.php'));
    }

    /**
     * Keep either HTTP surface's own refusals out of the error log.
     *
     * `Illuminate\Routing\Pipeline` reports every exception it renders, so without this a
     * `409 illegal_transition` — an integration calling send twice, which both surfaces
     * answer correctly and immediately — would be logged as an application error on every
     * retry. A log full of those hides the one exception that does matter, and an operator
     * paged for one learns nothing.
     *
     * The suppression is narrow in both directions. It applies only to requests under
     * `/api/v1` and under the facade's base path, so the signing UI, the console, and the
     * queue keep reporting the same exceptions exactly as before; and only to refusals the
     * surface's own map recognises, so anything genuinely unexpected is still reported in
     * full and still answers 500. Each surface is asked its own question, because the two
     * maps classify the same exception differently.
     *
     * Registered here rather than in bootstrap/app.php because it is a fact about these two
     * surface, not about the application, and it belongs next to the module that decides
     * what counts as a refusal.
     */
    private function silenceExpectedRefusals(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        if (! $handler instanceof Handler) {
            return;
        }

        $handler->reportable(function (Throwable $exception): ?bool {
            $request = $this->currentRequest();

            if (! $request instanceof Request) {
                return null;
            }

            // Returning false stops reporting; null lets the default reporting continue.
            return match (true) {
                $request->is('api/v1/*') => ApiErrorMap::isExpectedRefusal($exception) ? false : null,
                $request->is(FirmaProfile::BASE_PATH.'/*') => FirmaErrorMap::isExpectedRefusal($exception) ? false : null,
                default => null,
            };
        });
    }

    private function currentRequest(): ?Request
    {
        if ($this->app->runningInConsole() || ! $this->app->bound('request')) {
            return null;
        }

        $request = $this->app->make('request');

        return $request instanceof Request ? $request : null;
    }
}

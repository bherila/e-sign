<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Native;

use App\Domain\Integration\Native\EnvelopeDownloadLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * docs/security/review-2026-09.md finding A-7: the `{artifact}` pattern was
 * `[A-Za-z0-9._-]{1,128}`, which admits `.` and `..`. Nothing downstream treats the id as a path
 * today, and nothing ever should; the router now makes sure such an id never gets that far, on
 * every route that takes one. Percent-encoded forms are checked too, because the router matches
 * against the decoded path.
 */
class ArtifactRoutePatternTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const REFUSED = ['.', '..', '%2E', '%2E%2E', '%2e%2e', 'a.b', 'executed.pdf', '..%2F..', '%2F', '..%5C', '%5C'];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function artifactRoutes(): iterable
    {
        $workspace = (string) Str::ulid();
        $envelope = (string) Str::ulid();

        yield 'native API download' => ['/api/v1/envelopes/'.$envelope.'/artifacts/%s/download', 'api.v1.envelopes.artifacts.download'];
        yield 'signed download link' => ['/api/v1/downloads/'.$envelope.'/%s', EnvelopeDownloadLinks::ROUTE];
        yield 'workspace agreement download' => ['/workspaces/'.$workspace.'/agreements/'.$envelope.'/artifacts/%s/download', 'agreements.artifacts.download'];
    }

    #[DataProvider('artifactRoutes')]
    public function test_a_dot_segment_or_separator_never_reaches_an_artifact_route(string $template, string $name): void
    {
        foreach (self::REFUSED as $artifact) {
            $this->assertNotSame($name, $this->routeNameFor(sprintf($template, $artifact)), "`{$artifact}` reached {$name}.");
        }
    }

    /**
     * Every id a producer hands out still matches: finalization's artifact `public_id` is a
     * ULID, and the signed link for the whole export uses `evidence-bundle`.
     */
    #[DataProvider('artifactRoutes')]
    public function test_every_artifact_id_this_application_issues_still_matches(string $template, string $name): void
    {
        $this->assertSame($name, $this->routeNameFor(sprintf($template, (string) Str::ulid())));
        $this->assertSame($name, $this->routeNameFor(sprintf($template, strtolower((string) Str::ulid()))));

        if ($name === EnvelopeDownloadLinks::ROUTE) {
            $this->assertSame($name, $this->routeNameFor(sprintf($template, EnvelopeDownloadLinks::EVIDENCE_BUNDLE)));
        }
    }

    public function test_a_dot_segment_on_the_native_api_is_a_404(): void
    {
        $issued = NativeApiScenario::create()->credential();

        $this->getJson('/api/v1/envelopes/'.Str::ulid().'/artifacts/%2E%2E/download', NativeApiScenario::headers($issued))
            ->assertNotFound();
    }

    private function routeNameFor(string $uri): ?string
    {
        try {
            $route = $this->app['router']->getRoutes()->match(Request::create($uri));
        } catch (NotFoundHttpException) {
            return null;
        }

        return $route instanceof Route ? $route->getName() : null;
    }
}

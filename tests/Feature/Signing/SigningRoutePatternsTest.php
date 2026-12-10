<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Signing\Sessions\SigningToken;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * routes/signing.php promises that a malformed envelope or recipient identifier, or a token of
 * the wrong shape, is a 404 at the router rather than a query. A route registrar keeps a single
 * `where` attribute, so a group that called `whereUlid()` and then `where()` kept only the
 * second, and the identifiers went unconstrained without anything failing. Since
 * `GET /signing/{recipient}` stopped looking its identifier up (docs/security/review-2026-09.md
 * finding G-3), the router's constraint is the only thing between a malformed one and the form.
 */
class SigningRoutePatternsTest extends TestCase
{
    private const ULID = '[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}';

    public function test_every_guest_route_constrains_every_identifier_it_takes(): void
    {
        $checked = 0;

        /** @var Route $route */
        foreach ($this->app['router']->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'signing.')) {
                continue;
            }

            foreach ($route->parameterNames() as $parameter) {
                $expected = match ($parameter) {
                    'envelope', 'recipient' => self::ULID,
                    'token' => '[A-Za-z0-9_-]{'.SigningToken::ENCODED_LENGTH.'}',
                    'position' => '[0-9]+',
                    default => null,
                };

                $this->assertNotNull($expected, "Unexpected parameter {{$parameter}} on {$route->uri()}.");
                $this->assertSame($expected, $route->wheres[$parameter] ?? null, "{{$parameter}} on {$route->uri()} is unconstrained.");
                $checked++;
            }
        }

        $this->assertGreaterThan(10, $checked);
    }

    public function test_a_malformed_identifier_is_a_404(): void
    {
        $this->get('/signing/not-a-ulid')->assertNotFound();
        $this->get('/sign/not-a-ulid/session')->assertNotFound();
        $this->get('/sign/not-a-ulid/'.str_repeat('a', SigningToken::ENCODED_LENGTH))->assertNotFound();
    }
}

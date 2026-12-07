<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A scope a request needs only because of what its body says, enforced on the route.
 *
 *     ->middleware(RequireScopeForField::class.':contract,contracts:write')
 *
 * reads "a request that says anything about `contract`, `null` included, also needs
 * `contracts:write`", on top of whatever `require-scope` the route names. Several scopes after
 * the field mean all of them, as with `require-scope`.
 *
 * It is a middleware rather than a check in the controller so that it runs before
 * {@see ApiIdempotency}: a replayed response is only handed to a caller that may make the
 * request now, and a check the controller makes is one a replay never reaches.
 */
class RequireScopeForField
{
    public function __construct(private readonly CurrentPrincipal $principal) {}

    /**
     * @throws ApiException `insufficient_scope` when the field is present and a scope is not granted.
     */
    public function handle(Request $request, Closure $next, string $field, string ...$scopes): Response
    {
        if ($scopes === []) {
            throw new InvalidArgumentException(
                'RequireScopeForField needs a field and at least one scope, for example :contract,contracts:write.'
            );
        }

        if ($request->has($field)) {
            foreach ($scopes as $value) {
                $scope = Scope::fromValue($value);

                if (! $this->principal->hasScope($scope)) {
                    throw ApiException::of(
                        ErrorCode::InsufficientScope,
                        "A request that sets '{$field}' needs the {$scope->value} scope as well.",
                        ['required_scope' => $scope->value],
                    );
                }
            }
        }

        return $next($request);
    }
}

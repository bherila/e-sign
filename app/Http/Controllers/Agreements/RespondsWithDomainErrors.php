<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agreements;

use App\Domain\Integration\Native\ApiErrorMap;
use Closure;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * The sender pages' JSON actions answer a refusal exactly as the native API does —
 * `{"error": {"code", "message", "details"}}` with the same status — because they call the
 * same domain services and the page shows the service's own sentence. One translation
 * (ApiErrorMap), so a refusal reads the same to a person and to an integration.
 */
trait RespondsWithDomainErrors
{
    /**
     * @param  Closure(): JsonResponse  $action
     */
    protected function answering(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (Throwable $exception) {
            $error = ApiErrorMap::translate($exception);

            if (! ApiErrorMap::isExpectedRefusal($exception)) {
                report($exception);
            }

            return response()->json($error->toArray(), $error->status());
        }
    }
}

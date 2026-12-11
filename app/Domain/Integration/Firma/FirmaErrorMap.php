<?php

declare(strict_types=1);

namespace App\Domain\Integration\Firma;

use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ErrorCode;
use App\Domain\Preparation\Contracts\DocumentReadUnavailable;
use App\Domain\Preparation\Geometry\InvalidGeometryException;
use App\Domain\Preparation\Geometry\UndeclaredCoordinateConventionException;
use App\Domain\Preparation\Schema\InvalidFieldSchemaException;
use App\Domain\Preparation\Schema\ValidationError;
use App\Domain\Preparation\Templates\TemplateStateException;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Exceptions\DocumentSetChangeRejected;
use App\Domain\Signing\Exceptions\FieldSubmissionRejected;
use App\Domain\Signing\Exceptions\IllegalTransition;
use App\Domain\Signing\Exceptions\InvalidEnvelopeSnapshot;
use App\Domain\Signing\Exceptions\SendPreconditionsFailed;
use App\Domain\Signing\Exceptions\SigningException;
use App\Domain\Signing\Exceptions\StaleEnvelope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Every way the facade can fail, mapped into the upstream error envelope once.
 *
 * This is deliberately a *second* map beside App\Domain\Integration\Native\ApiErrorMap, and
 * not a wrapper around it. The two surfaces owe different bodies, different status codes for
 * the same refusal, and different vocabularies; collapsing them would mean one client's
 * contract changing whenever the other's did (`docs/HANDOFF.md` section 10).
 *
 * The domain exceptions themselves are untouched. A signing rule refuses in the state
 * machine's own words and only its presentation is decided here, which is what keeps the
 * rules out of the compatibility controllers (AGENTS.md, "One state machine").
 *
 * ## Where the status codes differ from the native API
 *
 * The native API answers `422` for a body it validated and then refused, and `409` only for
 * a state conflict. Upstream answers `400` for most refusals and `409` for the state ones,
 * so that is what the facade answers. A consumer written against upstream branches on the
 * status before it looks at the body, and a `422` where it expects a `400` is a bug in our
 * compatibility, not in its client.
 */
final class FirmaErrorMap
{
    public static function translate(Throwable $exception): FirmaException
    {
        return match (true) {
            $exception instanceof FirmaException => $exception,

            // The Form Requests speak this one. Upstream's `Error.details` is a free-form
            // object, so the field errors go there unchanged.
            $exception instanceof ValidationException => FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'The request body did not validate.',
                ['fields' => $exception->errors()],
            ),

            // Send twice, cancel a finished request, patch one that is already out. Upstream
            // answers 409 for the cancel case and 400 for the patch case; 409 is the more
            // useful of the two everywhere, because it is the one a client must not retry.
            $exception instanceof IllegalTransition => self::illegalTransition($exception),

            $exception instanceof StaleEnvelope => FirmaException::of(
                FirmaErrorCode::InvalidState,
                $exception->getMessage(),
                ['subject' => $exception->subject, 'expected_version' => $exception->expectedVersion],
            ),

            // Every reason at once. Upstream's `SigningRequestUser.ready_to_send` is the
            // shape a consumer reads for this; `/users` reports it per recipient and the
            // reasons are repeated here so a failed send needs no second call.
            $exception instanceof SendPreconditionsFailed => FirmaException::of(
                FirmaErrorCode::UnprocessableEntity,
                $exception->getMessage(),
                ['problems' => $exception->problems],
            ),

            $exception instanceof FieldSubmissionRejected => FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                $exception->getMessage(),
                ['field' => $exception->fieldId, 'reason' => $exception->reason],
            ),

            $exception instanceof InvalidFieldSchemaException => FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'The fields could not be placed on the document: '.$exception->getMessage(),
                ['errors' => array_map(
                    static fn (ValidationError $error): array => $error->toArray(),
                    $exception->result->errors,
                )],
            ),

            // A set over the page limit is the one snapshot refusal upstream would call a set
            // that is too large (issue #298), as a draft's set change refused for pages is.
            $exception instanceof InvalidEnvelopeSnapshot => FirmaException::of(
                $exception->reason === DocumentSetChangeRejected::TOO_MANY_PAGES ? FirmaErrorCode::DocumentSetTooLarge : FirmaErrorCode::InvalidRequest,
                $exception->getMessage(),
                ['reason' => $exception->reason],
            ),

            // A coordinate the profile's own convention cannot express: a percentage outside
            // 0..100, or a rectangle that would leave the page. Never reinterpreted as
            // points (`AGENTS.md`, disagreement D4).
            $exception instanceof InvalidGeometryException,
            $exception instanceof UndeclaredCoordinateConventionException => FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                $exception->getMessage(),
            ),

            $exception instanceof TemplateStateException => FirmaException::of(
                FirmaErrorCode::UnprocessableEntity,
                $exception->getMessage(),
                ['reason' => $exception->reason],
            ),

            $exception instanceof DocumentSetChangeRejected => self::documentSetChange($exception),

            $exception instanceof SigningException => FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                $exception->getMessage(),
                ['reason' => $exception->code()],
            ),

            $exception instanceof FinalizationException => FirmaException::of(
                FirmaErrorCode::NoDocumentAvailable,
                $exception->getMessage(),
            ),

            // Deliberately **not** mapped: App\Domain\Preparation\Documents\
            // DocumentStorageException. Its messages interpolate the disk name, the object
            // path, and the driver's own error text, so putting one on the wire would leak a
            // storage key from a public endpoint — and a storage outage answered as a client
            // error would have the caller retry a body that was never wrong. It falls to the
            // default arm: a fixed sentence, a 500, and a `report()`. The native
            // App\Domain\Integration\Native\ApiErrorMap leaves it unmapped for the same
            // reason.

            // A document read that failed on the service side. The facade's vocabulary has no
            // retryable server error, so it is upstream's 500 — never `invalid_request`, which
            // would have a consumer "fix" a body that was never wrong. The exception's own message
            // can name the host's PHP binary, so the caller is given the fixed sentence.
            $exception instanceof DocumentReadUnavailable => FirmaException::of(
                FirmaErrorCode::InternalError,
                $exception->publicMessage(),
            ),

            $exception instanceof ApiException => self::fromNative($exception),

            $exception instanceof ModelNotFoundException => FirmaException::notFound('signing request'),

            $exception instanceof AuthorizationException => FirmaException::of(
                FirmaErrorCode::Forbidden,
                'This API key may not perform that action.',
            ),

            $exception instanceof HttpExceptionInterface => self::fromHttpException($exception),

            default => self::unexpected($exception),
        };
    }

    /**
     * A state conflict, in this surface's tokens.
     *
     * One case is named separately: a send attempted on a request that already went out.
     * Upstream's current reference answers that `409` with a dedicated already-sent code —
     * the correction it published to the pinned document's `400` example — because a client
     * retrying a send branches on exactly this refusal. A send attempted on a request that
     * was cancelled, declined, or expired keeps the generic token; the status is `409` either
     * way, for the reason the `translate()` arm gives. Recipient transitions cannot be a `send`, so the
     * state lookup failing to resolve an envelope state settles the question the other way.
     */
    private static function illegalTransition(IllegalTransition $exception): FirmaException
    {
        $from = EnvelopeState::tryFrom($exception->from);

        // Upstream: "A sent, finished, cancelled or declined signing request answers
        // `409 DOCUMENT_SET_LOCKED`" on every /documents mutation.
        if ($exception->transition === 'change_documents') {
            return FirmaException::of(
                FirmaErrorCode::DocumentSetLocked,
                'This signing request is no longer a draft, so its documents cannot change. A correction is a new '
                .'signing request.',
                ['from' => $exception->from],
            );
        }

        $alreadySent = $exception->transition === 'send' && $from !== null && in_array($from, [
            EnvelopeState::Sent,
            EnvelopeState::InProgress,
            EnvelopeState::Finalizing,
            EnvelopeState::Completed,
            EnvelopeState::FinalizationFailed,
        ], true);

        // A send or a cancel on a request that already ended says how it ended, as upstream
        // does, so a client can tell "the counterparty said no" from "we withdrew it" without
        // a second call. Every other refused move keeps the generic token.
        $ended = in_array($exception->transition, ['send', 'cancel'], true)
            ? match ($from) {
                EnvelopeState::Declined => FirmaErrorCode::Declined,
                EnvelopeState::Cancelled => FirmaErrorCode::AlreadyCancelled,
                EnvelopeState::Expired => FirmaErrorCode::Expired,
                default => null,
            }
        : null;

        return FirmaException::of(
            $alreadySent ? FirmaErrorCode::AlreadySent : ($ended ?? FirmaErrorCode::InvalidState),
            $exception->getMessage(),
            ['transition' => $exception->transition, 'from' => $exception->from],
        );
    }

    private static function documentSetChange(DocumentSetChangeRejected $exception): FirmaException
    {
        $code = match ($exception->reason) {
            DocumentSetChangeRejected::NOT_FOUND => FirmaErrorCode::DocumentNotFound,
            DocumentSetChangeRejected::TOO_MANY => FirmaErrorCode::MaxDocumentsExceeded,
            DocumentSetChangeRejected::TOO_LARGE, DocumentSetChangeRejected::TOO_MANY_PAGES => FirmaErrorCode::DocumentSetTooLarge,
            DocumentSetChangeRejected::INVALID_ORDER => FirmaErrorCode::InvalidDocumentOrder,
            DocumentSetChangeRejected::MIN_DOCUMENTS => FirmaErrorCode::MinDocumentsRequired,
            DocumentSetChangeRejected::PAGE_COUNT_MISMATCH => FirmaErrorCode::PageCountMismatch,
            DocumentSetChangeRejected::DIMENSION_MISMATCH => FirmaErrorCode::DimensionMismatch,
            default => FirmaErrorCode::InvalidRequest,
        };

        return FirmaException::of(
            $code,
            $exception->getMessage(),
            ['reason' => $exception->reason, ...$exception->details],
        );
    }

    /** Whether this is a refusal the facade states plainly, rather than a deployment fault. */
    public static function isExpectedRefusal(Throwable $exception): bool
    {
        return self::translate($exception)->errorCode !== FirmaErrorCode::InternalError;
    }

    public static function defaultMessage(FirmaErrorCode $code): string
    {
        return match ($code) {
            FirmaErrorCode::Unauthorized => 'No usable API key was presented.',
            FirmaErrorCode::Forbidden => 'This API key is not granted the scope this endpoint requires.',
            FirmaErrorCode::NotFound => 'No signing request with that id exists in this workspace.',
            default => 'The request could not be completed.',
        };
    }

    /**
     * Translate a refusal raised by the shared native services.
     *
     * `EnvelopeService`, `TemplateCatalog`, and `IdempotencyStore` are the same objects the
     * native API calls — that is the point — so they naturally speak `ErrorCode`. Their
     * refusals are re-dressed here rather than re-implemented, so the facade cannot drift
     * from the tenancy and lookup rules those services enforce.
     */
    private static function fromNative(ApiException $exception): FirmaException
    {
        $code = match ($exception->errorCode) {
            ErrorCode::InvalidCredential => FirmaErrorCode::Unauthorized,
            ErrorCode::InsufficientScope => FirmaErrorCode::Forbidden,
            ErrorCode::NotFound => FirmaErrorCode::NotFound,
            ErrorCode::IllegalTransition, ErrorCode::Conflict, ErrorCode::IdempotencyKeyInFlight => FirmaErrorCode::InvalidState,
            ErrorCode::NotCompleted => FirmaErrorCode::NoDocumentAvailable,
            ErrorCode::Unsupported => FirmaErrorCode::Unsupported,
            ErrorCode::SendPreconditionsFailed, ErrorCode::TemplateState => FirmaErrorCode::UnprocessableEntity,
            ErrorCode::InternalError => FirmaErrorCode::InternalError,
            default => FirmaErrorCode::InvalidRequest,
        };

        return new FirmaException($code, $exception->getMessage(), $exception->details);
    }

    private static function fromHttpException(HttpExceptionInterface&Throwable $exception): FirmaException
    {
        $code = match ($exception->getStatusCode()) {
            Response::HTTP_BAD_REQUEST => FirmaErrorCode::InvalidRequest,
            Response::HTTP_UNAUTHORIZED => FirmaErrorCode::Unauthorized,
            Response::HTTP_FORBIDDEN => FirmaErrorCode::Forbidden,
            // A malformed id caught by the router, an expired signed download URL, and an
            // unknown route under this prefix are all "there is nothing here for you".
            Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED => FirmaErrorCode::NotFound,
            Response::HTTP_CONFLICT => FirmaErrorCode::InvalidState,
            Response::HTTP_UNPROCESSABLE_ENTITY => FirmaErrorCode::UnprocessableEntity,
            Response::HTTP_NOT_IMPLEMENTED => FirmaErrorCode::Unsupported,
            default => null,
        };

        if ($code === null) {
            return self::unexpected($exception);
        }

        $message = trim($exception->getMessage());

        return FirmaException::of($code, $message === '' ? self::defaultMessage($code) : $message);
    }

    private static function unexpected(Throwable $exception): FirmaException
    {
        return FirmaException::of(
            FirmaErrorCode::InternalError,
            'The request could not be completed. The failure has been recorded; quote the time and the endpoint when reporting it.',
            self::debugDetails($exception),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function debugDetails(Throwable $exception): ?array
    {
        if (! config('app.debug') || app()->environment('production')) {
            return null;
        }

        // Class and message only. Never a trace and never a file path: even a local body
        // gets pasted into a ticket.
        return ['exception' => $exception::class, 'exception_message' => $exception->getMessage()];
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Contracts\Import\ImportRefused;
use App\Domain\Contracts\Import\InvalidImport;
use App\Domain\Contracts\Lifecycle\ContractChangeRefused;
use App\Domain\Contracts\Lifecycle\InvalidContractChange;
use App\Domain\Contracts\Terms\InvalidContractTerms;
use App\Domain\Delivery\Events\Exceptions\InvitationResendRefused;
use App\Domain\Delivery\Outbound\Exceptions\DestinationRefusedException;
use App\Domain\Delivery\Webhooks\Exceptions\UnknownEventNameException;
use App\Domain\Preparation\Anchoring\AnchorDocumentUnavailable;
use App\Domain\Preparation\Contracts\DocumentReadUnavailable;
use App\Domain\Preparation\Schema\InvalidFieldSchemaException;
use App\Domain\Preparation\Schema\ValidationError;
use App\Domain\Preparation\Templates\TemplateStateException;
use App\Domain\Signing\Exceptions\ContactCorrectionRefused;
use App\Domain\Signing\Exceptions\FieldSubmissionRejected;
use App\Domain\Signing\Exceptions\IllegalTransition;
use App\Domain\Signing\Exceptions\InvalidEnvelopeSnapshot;
use App\Domain\Signing\Exceptions\SendPreconditionsFailed;
use App\Domain\Signing\Exceptions\SigningException;
use App\Domain\Signing\Exceptions\StaleEnvelope;
use BWH\Auth\OAuth\Session\ProviderStatusUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Every way the native API can fail, mapped once.
 *
 * The domain modules refuse things in their own vocabulary — an illegal transition, a stale
 * compare-and-swap, a rejected field value, a refused webhook destination — and each of those
 * refusals owes a different HTTP answer. This is the single translation table. It lives in
 * the Integration module rather than in a controller so that both HTTP surfaces map the same
 * exception the same way, and so a new domain exception has exactly one place to be handled.
 *
 * The classification also decides what gets **logged**. Anything this map recognises is an
 * expected refusal: the caller asked for something the application will not do, was told
 * plainly why, and nothing is wrong with the deployment. Only the default arm — an exception
 * nobody anticipated — is an application fault, and only that is reported.
 * {@see isExpectedRefusal()} is what App\Providers\IntegrationServiceProvider uses to keep a
 * `409` off the error log.
 *
 * Nothing here puts a file path, a stack trace, or SQL into a body. An unexpected failure
 * gets a fixed sentence; the detail goes to the reporter, where an operator can see all of it.
 */
final class ApiErrorMap
{
    public static function translate(Throwable $exception): ApiException
    {
        return match (true) {
            $exception instanceof ApiException => $exception,

            $exception instanceof ValidationException => ApiException::of(
                ErrorCode::ValidationFailed,
                'The request body did not validate.',
                ['fields' => $exception->errors()],
            ),

            // Contract terms that cannot be recorded, every reason keyed under the request's own
            // `terms.<field>` so a form puts each one beside its input.
            $exception instanceof InvalidContractTerms => ApiException::of(
                ErrorCode::ValidationFailed,
                $exception->getMessage(),
                ['fields' => array_combine(
                    array_map(static fn (string $field): string => $field === 'terms' ? 'terms' : 'terms.'.$field, array_keys($exception->errors)),
                    array_values($exception->errors),
                )],
            ),

            // An import request that cannot be carried out as written, every reason keyed by field.
            $exception instanceof InvalidImport => ApiException::of(
                ErrorCode::ValidationFailed,
                $exception->getMessage(),
                ['fields' => $exception->errors],
            ),

            // An import the workspace's current state says no to.
            $exception instanceof ImportRefused => ApiException::of(
                match ($exception->reason) {
                    ImportRefused::NOT_FOUND => ErrorCode::NotFound,
                    ImportRefused::CONFLICT => ErrorCode::ImportConflict,
                    default => ErrorCode::Conflict,
                },
                $exception->getMessage(),
                ['reason' => $exception->reason] + $exception->details,
            ),

            // A change to a contract — a notice, a move, an envelope sent against one — that cannot
            // be carried out as written, every reason keyed by the request's own fields.
            $exception instanceof InvalidContractChange => ApiException::of(
                ErrorCode::ValidationFailed,
                $exception->getMessage(),
                ['fields' => $exception->errors],
            ),

            // A change the contract's current state says no to: a legal hold, a move into the
            // contract it is already in, a link on an envelope that has been sent.
            $exception instanceof ContractChangeRefused => ApiException::of(
                $exception->reason === ContractChangeRefused::NOT_FOUND ? ErrorCode::NotFound : ErrorCode::Conflict,
                $exception->getMessage(),
                ['reason' => $exception->reason] + $exception->details,
            ),

            // A signed upload or download URL that was altered or has expired. The signature is
            // the route's credential, so it is answered like any other unusable credential.
            $exception instanceof InvalidSignatureException => ApiException::of(
                ErrorCode::InvalidCredential,
                'This signed URL is not valid or has expired. Request a new one.',
            ),

            // The move is illegal from this state no matter who asks: send twice, cancel a
            // completed envelope, patch one that is already out.
            $exception instanceof IllegalTransition => ApiException::of(
                ErrorCode::IllegalTransition,
                $exception->getMessage(),
                ['transition' => $exception->transition, 'from' => $exception->from],
            ),

            // The move was legal and somebody else made it first. Re-read and retry.
            $exception instanceof StaleEnvelope => ApiException::of(
                ErrorCode::Conflict,
                $exception->getMessage(),
                ['subject' => $exception->subject, 'expected_version' => $exception->expectedVersion],
            ),

            // Not a validation failure: the field set is fine and the document could not be read on
            // the service side. A 422 would tell the caller to correct a document that needs no
            // correcting, and would land in the bucket clients never retry.
            $exception instanceof AnchorDocumentUnavailable => ApiException::of(
                ErrorCode::DocumentUnavailable,
                $exception->getMessage(),
                ['retryable' => true],
            ),

            // The same failure one layer down, from a read that was not resolving anchors. Its own
            // message can name the host's PHP binary, so the caller is given the fixed sentence.
            $exception instanceof DocumentReadUnavailable => ApiException::of(
                ErrorCode::DocumentUnavailable,
                $exception->publicMessage(),
                ['retryable' => true],
            ),

            // The identity provider could not vouch for an OAuth token's person. Fail closed, and
            // say it is retryable: the package's own rendering of this is a 503 with Retry-After,
            // and a 500 would put a provider outage in the bucket clients never retry.
            $exception instanceof ProviderStatusUnavailable => ApiException::of(
                ErrorCode::IdentityProviderUnavailable,
                'Sign-in verification is temporarily unavailable. Please retry.',
                ['retryable' => true],
            ),

            // Every reason at once, because send is the last cheap moment to fix any of them.
            // A sender's "Resend invitation" that was not done. Too soon is a 429 the caller
            // waits out; the other two are the state saying no, which a retry cannot change.
            $exception instanceof InvitationResendRefused => ApiException::of(
                $exception->reason === InvitationResendRefused::TOO_SOON ? ErrorCode::TooManyRequests : ErrorCode::Conflict,
                $exception->getMessage(),
                array_filter([
                    'reason' => $exception->reason,
                    'retry_after_seconds' => $exception->retryAfterSeconds,
                ], static fn (mixed $value): bool => $value !== null),
            ),

            // A correction after send that the recipient's own state forbids: they have acted, they
            // only receive a copy, or they have already filled in fields. The state saying no.
            $exception instanceof ContactCorrectionRefused => ApiException::of(
                ErrorCode::Conflict,
                $exception->getMessage(),
                ['reason' => $exception->reason],
            ),

            $exception instanceof SendPreconditionsFailed => ApiException::of(
                ErrorCode::SendPreconditionsFailed,
                $exception->getMessage(),
                ['problems' => $exception->problems],
            ),

            $exception instanceof FieldSubmissionRejected => ApiException::of(
                ErrorCode::FieldRejected,
                $exception->getMessage(),
                ['field' => $exception->fieldId, 'reason' => $exception->reason],
            ),

            // The structured errors when the snapshot carried any — a schema that does not import
            // brings the importer's own list. Without them a caller reading
            // `reason: invalid_field_schema` has to guess which of a dozen rules it broke, and the
            // codes that say something specific — `coordinate_too_precise`, the anchor codes — would
            // survive only inside a sentence.
            $exception instanceof InvalidEnvelopeSnapshot => ApiException::of(
                ErrorCode::InvalidSnapshot,
                $exception->getMessage(),
                array_filter([
                    'reason' => $exception->reason,
                    'problems' => array_map(
                        static fn (ValidationError $error): array => $error->toArray(),
                        $exception->problems,
                    ),
                ], static fn (mixed $value): bool => $value !== []),
            ),

            // Every structured error, not only the first one flattened into a sentence. Codes
            // are API surface and a client is expected to branch on them — `coordinate_too_precise`
            // in particular says something a caller can act on that "invalid_field_schema" does not.
            $exception instanceof InvalidFieldSchemaException => ApiException::of(
                ErrorCode::InvalidSnapshot,
                $exception->getMessage(),
                [
                    'reason' => 'invalid_field_schema',
                    'problems' => array_map(
                        static fn (ValidationError $error): array => $error->toArray(),
                        $exception->errors(),
                    ),
                ],
            ),

            // Anything else the signing module refuses. `code()` is documented as a stable
            // identifier and part of the API surface, so it is passed through as the reason
            // rather than flattened away.
            $exception instanceof SigningException => ApiException::of(
                ErrorCode::ValidationFailed,
                $exception->getMessage(),
                ['reason' => $exception->code()],
            ),

            $exception instanceof TemplateStateException => ApiException::of(
                ErrorCode::TemplateState,
                $exception->getMessage(),
                ['reason' => $exception->reason],
            ),

            $exception instanceof DestinationRefusedException => ApiException::of(
                ErrorCode::DestinationRefused,
                $exception->getMessage(),
            ),

            $exception instanceof UnknownEventNameException => ApiException::of(
                ErrorCode::UnknownEventName,
                $exception->getMessage(),
            ),

            // A `firstOrFail()` behind a workspace-constrained query. Same answer as any
            // other missing resource: the caller learns nothing about other tenants.
            $exception instanceof ModelNotFoundException => ApiException::of(
                ErrorCode::NotFound,
                'No resource with that id exists in this workspace.',
            ),

            $exception instanceof AuthorizationException => ApiException::of(
                ErrorCode::InsufficientScope,
                'This API credential may not perform that action.',
            ),

            $exception instanceof HttpExceptionInterface => self::fromHttpException($exception),

            default => self::unexpected($exception),
        };
    }

    /**
     * Whether this is a refusal the API states plainly, rather than a fault.
     *
     * Used to keep expected answers out of the error log. A `409 illegal_transition` is the
     * API working: an operator paged for one would learn nothing, and a log full of them
     * hides the one exception that does matter.
     */
    public static function isExpectedRefusal(Throwable $exception): bool
    {
        // Answered plainly, but it is the deployment failing rather than the caller asking for
        // something refused, so it is reported like any other fault.
        if ($exception instanceof DocumentReadUnavailable) {
            return false;
        }

        return self::translate($exception)->errorCode !== ErrorCode::InternalError;
    }

    public static function defaultMessage(ErrorCode $code): string
    {
        return match ($code) {
            ErrorCode::InvalidCredential => 'No usable API credential was presented.',
            ErrorCode::InsufficientScope => 'This API credential is not granted the scope this endpoint requires.',
            ErrorCode::AgentSendDisabled => 'This connection may not cancel envelopes or resend invitations in this workspace.',
            ErrorCode::NotFound => 'No resource with that id exists in this workspace.',
            ErrorCode::MethodNotAllowed => 'That HTTP method is not allowed on this endpoint.',
            ErrorCode::TooManyRequests => 'Too many failed authentication attempts. Try again shortly.',
            default => 'The request could not be completed.',
        };
    }

    public static function codeForStatus(int $status): ErrorCode
    {
        return match ($status) {
            Response::HTTP_UNAUTHORIZED => ErrorCode::InvalidCredential,
            Response::HTTP_FORBIDDEN => ErrorCode::InsufficientScope,
            Response::HTTP_NOT_FOUND => ErrorCode::NotFound,
            Response::HTTP_METHOD_NOT_ALLOWED => ErrorCode::MethodNotAllowed,
            Response::HTTP_CONFLICT => ErrorCode::Conflict,
            Response::HTTP_UNPROCESSABLE_ENTITY => ErrorCode::ValidationFailed,
            Response::HTTP_TOO_MANY_REQUESTS => ErrorCode::TooManyRequests,
            Response::HTTP_NOT_IMPLEMENTED => ErrorCode::Unsupported,
            default => ErrorCode::InternalError,
        };
    }

    private static function fromHttpException(HttpExceptionInterface&Throwable $exception): ApiException
    {
        $code = match ($exception->getStatusCode()) {
            Response::HTTP_UNAUTHORIZED => ErrorCode::InvalidCredential,
            Response::HTTP_FORBIDDEN => ErrorCode::InsufficientScope,
            Response::HTTP_NOT_FOUND => ErrorCode::NotFound,
            Response::HTTP_METHOD_NOT_ALLOWED => ErrorCode::MethodNotAllowed,
            Response::HTTP_CONFLICT => ErrorCode::Conflict,
            Response::HTTP_TOO_MANY_REQUESTS => ErrorCode::TooManyRequests,
            Response::HTTP_NOT_IMPLEMENTED => ErrorCode::Unsupported,
            default => null,
        };

        if ($code === null) {
            return self::unexpected($exception);
        }

        $message = trim($exception->getMessage());

        return ApiException::of($code, $message === '' ? self::defaultMessage($code) : $message);
    }

    private static function unexpected(Throwable $exception): ApiException
    {
        return ApiException::of(
            ErrorCode::InternalError,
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

        // Class and message only, never the trace and never a file path: even a local body
        // gets pasted into a ticket.
        return ['exception' => $exception::class, 'exception_message' => $exception->getMessage()];
    }
}

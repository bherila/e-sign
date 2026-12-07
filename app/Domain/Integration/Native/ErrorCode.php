<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use Symfony\Component\HttpFoundation\Response;

/**
 * Every machine-readable error code the native API can return.
 *
 * The string values are the wire format. A client switches on them, so renaming one is a
 * breaking change exactly like renaming a field-schema validation code, and the OpenAPI
 * document enumerates them from this enum's own cases.
 *
 * Each code carries the status it is returned with, in one place, so a route cannot answer
 * `409 validation_failed` in one controller and `422 validation_failed` in another. Where a
 * domain exception already has a stable `code()` — the signing module's
 * App\Domain\Signing\Exceptions\SigningException hierarchy — the value here is that same
 * string, so a caller sees one vocabulary rather than a translation of one.
 */
enum ErrorCode: string
{
    /* ---------------------------------------------------------------- 401 / 403 */

    /** No credential, an unknown one, a revoked one, or an expired one. */
    case InvalidCredential = 'invalid_credential';

    /** A valid credential that was not granted the scope this route names. */
    case InsufficientScope = 'insufficient_scope';

    /**
     * An agent holding a person's OAuth token asked to cancel an envelope or resend an invitation,
     * and that person's agent permissions in the workspace do not let their agents send
     * (App\Http\Middleware\Api\EnsureAgentMaySend). Sending itself is asked for instead
     * (`202`, issue #252). Never returned to a service credential.
     */
    case AgentSendDisabled = 'agent_send_disabled';

    /* ------------------------------------------------------------------ 404 / 405 */

    /**
     * No such resource **in the caller's workspace**.
     *
     * Returned for another tenant's identifier as well as for one that does not exist
     * anywhere, and deliberately indistinguishable between the two: the lookup is
     * constrained by the principal's workspace before the identifier is used, so the API
     * never learns which it was either (docs/HANDOFF.md section 10).
     */
    case NotFound = 'not_found';

    case MethodNotAllowed = 'method_not_allowed';

    /* ------------------------------------------------------------------------ 409 */

    /** The transition does not exist from the state the envelope is in. */
    case IllegalTransition = 'illegal_transition';

    /** The move was legal but somebody else moved first. Re-read and retry. */
    case Conflict = 'conflict';

    /** Artifacts were asked for before finalization produced one. */
    case NotCompleted = 'not_completed';

    /** The same idempotency key is being replayed while the first attempt is still running. */
    case IdempotencyKeyInFlight = 'idempotency_key_in_flight';

    /**
     * This source system and source id were imported before, as something different. A repeat of
     * the same import is not this: it answers with what the first one created.
     */
    case ImportConflict = 'import_conflict';

    /* ------------------------------------------------------------------------ 422 */

    case ValidationFailed = 'validation_failed';

    /** The same idempotency key was presented with a different request. */
    case IdempotencyKeyReused = 'idempotency_key_reused';

    case InvalidCursor = 'invalid_cursor';

    /** The envelope is not ready to be sent; `details.problems` lists every reason at once. */
    case SendPreconditionsFailed = 'send_preconditions_failed';

    /** A field value was refused: unknown field, not the sender's to write, wrong type, frozen. */
    case FieldRejected = 'field_rejected';

    /** The snapshot an envelope would be built from is not usable. */
    case InvalidSnapshot = 'invalid_snapshot';

    /** A recipient id in the request is not one the field schema declares. */
    case UnknownRecipient = 'unknown_recipient';

    /** A template, version, or document is in a state this call cannot use. */
    case TemplateState = 'template_state';

    /** A webhook URL the outbound destination policy refuses. */
    case DestinationRefused = 'destination_refused';

    /** An event name that is neither in the compatibility profile nor prefixed `esign.`. */
    case UnknownEventName = 'unknown_event_name';

    /* ------------------------------------------------------------------------ 429 */

    /**
     * Too many failed authentications from this client address in the last minute.
     *
     * Counted on failures only, so a working integration never sees it. The answer carries
     * `Retry-After` (docs/security/review-2026-09.md finding A-1).
     */
    case TooManyRequests = 'too_many_requests';

    /* ------------------------------------------------------------------------ 501 */

    /**
     * Declared in this document and not implemented in this build.
     *
     * Fail closed (AGENTS.md): an option the API advertises but cannot honour is an error
     * with this code, never a success that quietly did something else.
     */
    case Unsupported = 'unsupported';

    /* ------------------------------------------------------------------------ 503 */

    /**
     * A document this service holds could not be read, so its anchors could not be resolved.
     *
     * Separate from `internal_error` because it says something a client can act on: nothing about
     * the request is wrong, and the same call may succeed on a retry. A 422 instead would tell a
     * sender to correct a field set that is valid, and put a transient failure in the bucket
     * clients never retry.
     */
    case DocumentUnavailable = 'document_unavailable';

    /**
     * The identity provider could not confirm that the person behind an OAuth access token is
     * still active, while provider identity enforcement is on (docs/operations/provider-identity.md).
     *
     * Fail closed and retryable: nothing ran, the token is not revoked, and the answer carries
     * `Retry-After`. A service credential never sees it; it is not a provider identity.
     */
    case IdentityProviderUnavailable = 'identity_provider_unavailable';

    /* ------------------------------------------------------------------------ 500 */

    case InternalError = 'internal_error';

    public function status(): int
    {
        return match ($this) {
            self::InvalidCredential => Response::HTTP_UNAUTHORIZED,
            self::InsufficientScope,
            self::AgentSendDisabled => Response::HTTP_FORBIDDEN,
            self::NotFound => Response::HTTP_NOT_FOUND,
            self::MethodNotAllowed => Response::HTTP_METHOD_NOT_ALLOWED,
            self::IllegalTransition,
            self::Conflict,
            self::NotCompleted,
            self::IdempotencyKeyInFlight,
            self::ImportConflict => Response::HTTP_CONFLICT,
            self::ValidationFailed,
            self::IdempotencyKeyReused,
            self::InvalidCursor,
            self::SendPreconditionsFailed,
            self::FieldRejected,
            self::InvalidSnapshot,
            self::UnknownRecipient,
            self::TemplateState,
            self::DestinationRefused,
            self::UnknownEventName => Response::HTTP_UNPROCESSABLE_ENTITY,
            self::TooManyRequests => Response::HTTP_TOO_MANY_REQUESTS,
            self::Unsupported => Response::HTTP_NOT_IMPLEMENTED,
            self::DocumentUnavailable,
            self::IdentityProviderUnavailable => Response::HTTP_SERVICE_UNAVAILABLE,
            self::InternalError => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}

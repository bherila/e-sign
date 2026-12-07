<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Integration\SendRequests\SendRequest;
use App\Domain\Integration\SendRequests\SendRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An agent's request to send a draft (issue #252), as the envelope's `send_request`.
 *
 * `state` is the request's state as it stands now: a pending request past `expires_at` reads
 * `expired`, and one whose draft has changed since it was asked reads `invalidated`, even before
 * anything has written that down (App\Domain\Integration\SendRequests\SendRequests::status()).
 * `approved` means a person approved it and the envelope was sent as them. `decline_reason` is
 * what the person who declined wrote, if anything, for the agent to read.
 *
 * @mixin SendRequest
 */
class SendRequestResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SendRequest $sendRequest */
        $sendRequest = $this->resource;
        $status = app(SendRequests::class)->status($sendRequest);

        return [
            'id' => $sendRequest->public_id,
            'state' => $status['state']->value,
            'requested_at' => $sendRequest->requested_at->toIso8601String(),
            'expires_at' => $sendRequest->expires_at->toIso8601String(),
            'requested_via' => $sendRequest->requested_via,
            'requested_by' => $sendRequest->askedByPerson()
                ? [
                    'type' => 'person',
                    'name' => $sendRequest->requestedBy?->name,
                    'client_name' => $sendRequest->oauth_client_name,
                ]
                : [
                    'type' => 'service_credential',
                    'name' => $sendRequest->service_credential_label,
                    'client_name' => null,
                ],
            'content_sha256' => $sendRequest->content_sha256,
            'settled_at' => $sendRequest->settled_at?->toIso8601String(),
            'settled_by' => $sendRequest->settledBy?->name,
            'decline_reason' => $sendRequest->decline_reason,
            'invalidated_reason' => $status['invalidated_reason'],
        ];
    }
}

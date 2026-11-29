<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of an envelope list: what a person scanning many agreements needs, without the
 * digests and document set {@see EnvelopeResource} carries. Fetch the envelope itself for those.
 *
 * Recipients are included because "who are we waiting for" is the question a list answers;
 * they are loaded with the page, never one query per row.
 *
 * @mixin Envelope
 */
class EnvelopeSummaryResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Envelope $envelope */
        $envelope = $this->resource;

        return [
            'id' => $envelope->public_id,
            'title' => $envelope->title,
            'state' => $envelope->state->value,
            'signing_mode' => $envelope->signing_mode->value,
            'source_template_version_id' => $envelope->source_template_version_id,
            'created_at' => $envelope->created_at?->toIso8601String(),
            'sent_at' => $envelope->sent_at?->toIso8601String(),
            'expires_at' => $envelope->expires_at?->toIso8601String(),
            'completed_at' => $envelope->completed_at?->toIso8601String(),
            'cancelled_at' => $envelope->cancelled_at?->toIso8601String(),
            'declined_at' => $envelope->declined_at?->toIso8601String(),
            'expired_at' => $envelope->expired_at?->toIso8601String(),
            'recipients' => array_map(
                static fn (EnvelopeRecipient $recipient): array => RecipientResource::make($recipient)->resolve($request),
                array_values($envelope->recipients->all()),
            ),
        ];
    }
}

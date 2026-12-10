<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Events\Models;

use App\Domain\Delivery\Events\EnvelopeMailIntents;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A committed envelope event that owes mail.
 *
 * Written by `App\Domain\Delivery\Events\DeliveryEnvelopeEventSink` inside the transition's
 * transaction, beside the outbox event it belongs to, so the obligation to write the event's
 * messages is as durable as the event itself. The scheduling job dispatched after the commit
 * is the fast path; `esign:delivery:relay` runs whatever it missed.
 *
 * `scheduled_at` is set in the same transaction that writes the messages
 * ({@see EnvelopeMailIntents::run()}), which is what makes running an intent twice harmless:
 * the second run finds it set and writes nothing.
 *
 * @property int $id
 * @property int $outbox_event_id
 * @property string $envelope_public_id
 * @property string $event_name
 * @property CarbonImmutable|null $scheduled_at
 * @property CarbonImmutable|null $created_at
 */
class EnvelopeMailIntent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'outbox_event_id',
        'envelope_public_id',
        'event_name',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<OutboxEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(OutboxEvent::class, 'outbox_event_id');
    }
}

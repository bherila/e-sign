<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A webhook the status refresh has published for a contract, so it is never published twice.
 *
 * Unique on (contract, event, period). `period` names what the event is about — the term end
 * (`term_end:2027-12-31`) or termination (`termination:2027-03-01`) — so a renewed term, or a
 * corrected date, is a new period and gets its own event, and the same one never does.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $event
 * @property string $period
 * @property string|null $outbox_event_id
 * @property CarbonImmutable $emitted_at
 */
class ContractNotification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'contract_id',
        'event',
        'period',
        'outbox_event_id',
        'emitted_at',
    ];

    protected function casts(): array
    {
        return [
            'emitted_at' => 'immutable_datetime',
        ];
    }
}

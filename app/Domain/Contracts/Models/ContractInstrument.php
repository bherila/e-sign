<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One executed document in a contract's history.
 *
 * Exactly one source: a completed envelope signed here (`envelope_id`), or an imported record
 * (added by import). `envelope_id` is unique, so an envelope is the source of at most one
 * instrument anywhere.
 *
 * @property int $id
 * @property string $public_id
 * @property int $contract_id
 * @property int $sequence
 * @property InstrumentKind $kind
 * @property bool $restates
 * @property InstrumentSource $source
 * @property int|null $envelope_id
 * @property CarbonImmutable|null $executed_at
 * @property CarbonImmutable|null $effective_at
 * @property string $attached_by_type
 * @property string|null $attached_by_id
 * @property string|null $attached_by_label
 * @property CarbonImmutable $attached_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ContractInstrument extends Model
{
    protected $fillable = [
        'contract_id',
        'sequence',
        'kind',
        'restates',
        'source',
        'envelope_id',
        'executed_at',
        'effective_at',
        'attached_by_type',
        'attached_by_id',
        'attached_by_label',
        'attached_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'kind' => InstrumentKind::class,
            'restates' => 'boolean',
            'source' => InstrumentSource::class,
            'executed_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
            'attached_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $instrument): void {
            if (($instrument->public_id ?? '') === '') {
                $instrument->public_id = (string) Str::ulid();
            }
        });
    }

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * The term entries credited to this instrument, oldest first.
     *
     * @return HasMany<ContractTerm, $this>
     */
    public function terms(): HasMany
    {
        return $this->hasMany(ContractTerm::class, 'instrument_id')->orderBy('id');
    }

    /**
     * The completed envelope this instrument is, for an `envelope` source.
     *
     * Includes a soft-deleted envelope: retention removing an agreement's bytes does not
     * rewrite the history that it existed.
     *
     * @return BelongsTo<Envelope, $this>
     */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class)->withTrashed();
    }
}

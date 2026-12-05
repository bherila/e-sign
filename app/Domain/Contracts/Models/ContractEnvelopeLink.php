<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An envelope sent against an existing contract: which contract, and as what.
 *
 * Owned here, keyed by the envelope, and invisible to Signing and Preparation — an envelope
 * carries no trace of contracts, so the module direction holds. Written by
 * `Lifecycle\EnvelopeContractLinks` while the envelope is a draft, and read once, by
 * `ContractRecorder`, when it completes.
 *
 * `effective_date` is a calendar date the sender stated (`Y-m-d`), kept as text and never cast to
 * an instant.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $envelope_id
 * @property int $contract_id
 * @property InstrumentKind $kind
 * @property bool $restates
 * @property string|null $effective_date
 * @property string $linked_by_type
 * @property string|null $linked_by_id
 * @property string|null $linked_by_label
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ContractEnvelopeLink extends Model
{
    protected $fillable = [
        'workspace_id',
        'envelope_id',
        'contract_id',
        'kind',
        'restates',
        'effective_date',
        'linked_by_type',
        'linked_by_id',
        'linked_by_label',
    ];

    protected function casts(): array
    {
        return [
            'kind' => InstrumentKind::class,
            'restates' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $link): void {
            if (($link->public_id ?? '') === '') {
                $link->public_id = (string) Str::ulid();
            }
        });
    }

    /** The stated effective date as `Y-m-d`, however the engine hands a DATE column back. */
    public function effectiveDate(): ?string
    {
        $value = $this->getRawOriginal('effective_date') ?? $this->effective_date;

        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /** @return BelongsTo<Envelope, $this> */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class)->withTrashed();
    }
}

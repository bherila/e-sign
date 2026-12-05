<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One instrument moved from one contract to another (docs/contracts/README.md, "Moving an
 * instrument").
 *
 * Append-only, like terms and the audit trail: a move is an event, not an edit, and this row is
 * what keeps the earlier link on record after the instrument itself names its new contract. A
 * move back is another row.
 *
 * @property int $id
 * @property string $public_id
 * @property int $instrument_id
 * @property int $from_contract_id
 * @property int $to_contract_id
 * @property int $from_sequence
 * @property int $to_sequence
 * @property string $reason
 * @property string $moved_by_type
 * @property string|null $moved_by_id
 * @property string|null $moved_by_label
 * @property CarbonImmutable $moved_at
 * @property CarbonImmutable|null $created_at
 */
class ContractInstrumentMove extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'instrument_id',
        'from_contract_id',
        'to_contract_id',
        'from_sequence',
        'to_sequence',
        'reason',
        'moved_by_type',
        'moved_by_id',
        'moved_by_label',
        'moved_at',
    ];

    protected function casts(): array
    {
        return [
            'from_sequence' => 'integer',
            'to_sequence' => 'integer',
            'moved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $move): void {
            if (($move->public_id ?? '') === '') {
                $move->public_id = (string) Str::ulid();
            }
        });

        static::updating(static function (): never {
            throw new RuntimeException('contract_instrument_moves is append-only; a move back is another move.');
        });

        static::deleting(static function (): never {
            throw new RuntimeException('contract_instrument_moves is append-only; a move cannot be deleted.');
        });
    }

    /** @return BelongsTo<ContractInstrument, $this> */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(ContractInstrument::class, 'instrument_id');
    }

    /** @return BelongsTo<Contract, $this> */
    public function fromContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'from_contract_id');
    }

    /** @return BelongsTo<Contract, $this> */
    public function toContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'to_contract_id');
    }
}

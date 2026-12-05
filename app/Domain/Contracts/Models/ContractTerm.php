<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use App\Domain\Contracts\Enums\TermField;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One term entry: a field set on an instrument, by someone, at a time, for a reason.
 *
 * Append-only by construction and by enforcement — a correction is a new row, and the latest row
 * per instrument and field (highest `id`) is the one in force. `value` is canonical text (see
 * {@see TermField::normalise()}); NULL is a value, not an absence.
 *
 * @property int $id
 * @property string $public_id
 * @property int $contract_id
 * @property int $instrument_id
 * @property string $change_id
 * @property string $field
 * @property string|null $value
 * @property string|null $note
 * @property string|null $source {@see self::SOURCE_FIELD_VALUE}, or null for a value given by a person or an import.
 * @property string|null $source_field_id The envelope field the value was read from.
 * @property string $set_by_type
 * @property string|null $set_by_id
 * @property string|null $set_by_label
 * @property CarbonImmutable $set_at
 * @property CarbonImmutable|null $created_at
 */
class ContractTerm extends Model
{
    public const UPDATED_AT = null;

    /** Read from a signed envelope's field through the field's term role (issue #230). */
    public const SOURCE_FIELD_VALUE = 'field_value';

    protected $fillable = [
        'contract_id',
        'instrument_id',
        'change_id',
        'field',
        'value',
        'note',
        'source',
        'source_field_id',
        'set_by_type',
        'set_by_id',
        'set_by_label',
        'set_at',
    ];

    protected function casts(): array
    {
        return [
            'set_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $term): void {
            if (($term->public_id ?? '') === '') {
                $term->public_id = (string) Str::ulid();
            }
        });

        static::updating(static function (): never {
            throw new RuntimeException('contract_terms is append-only; record a correction as a new entry.');
        });

        static::deleting(static function (): never {
            throw new RuntimeException('contract_terms is append-only; a term entry cannot be deleted.');
        });
    }

    /**
     * Every entry on the instruments a contract holds **now**, oldest first.
     *
     * Terms belong to the document that states them, so they follow an instrument that is moved:
     * this reads them through the instruments rather than through `contract_id`, which records
     * the contract the instrument was in when the entry was written and is never rewritten.
     *
     * @return Builder<self>
     */
    public static function forContract(int $contractId): Builder
    {
        return self::query()
            ->whereIn('instrument_id', ContractInstrument::query()->select('id')->where('contract_id', $contractId))
            ->orderBy('id');
    }

    public function termField(): ?TermField
    {
        return TermField::tryFrom($this->field);
    }

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /** @return BelongsTo<ContractInstrument, $this> */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(ContractInstrument::class, 'instrument_id');
    }
}

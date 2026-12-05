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
use LogicException;

/**
 * One executed document in a contract's history.
 *
 * Exactly one source: a completed envelope signed here (`envelope_id`), an agreement executed
 * somewhere else and imported (`imported_record_id`), or a notice nobody signed that was recorded
 * (`recorded`: no envelope; `imported_record_id` names the letter when one was kept, and `note`
 * the reason given). The columns must match `source`; saving anything else throws. Both
 * references are unique, so an envelope or an imported record belongs to at most one instrument
 * anywhere.
 *
 * `contract_id` is where the instrument is now. A move rewrites it (and `sequence`) and appends a
 * {@see ContractInstrumentMove}, which is where the earlier link stays on record.
 *
 * @property int $id
 * @property string $public_id
 * @property int $contract_id
 * @property int $sequence
 * @property InstrumentKind $kind
 * @property bool $restates
 * @property InstrumentSource $source
 * @property int|null $envelope_id
 * @property int|null $imported_record_id
 * @property CarbonImmutable|null $executed_at
 * @property CarbonImmutable|null $effective_at
 * @property string|null $note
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
        'imported_record_id',
        'executed_at',
        'effective_at',
        'attached_by_type',
        'attached_by_id',
        'attached_by_label',
        'attached_at',
        'note',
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

        static::saving(static function (self $instrument): void {
            $envelope = $instrument->envelope_id !== null;
            $imported = $instrument->imported_record_id !== null;

            $consistent = match ($instrument->source) {
                InstrumentSource::Envelope => $envelope && ! $imported,
                InstrumentSource::Imported => $imported && ! $envelope,
                InstrumentSource::Recorded => ! $envelope,
            };

            if (! $consistent) {
                throw new LogicException(sprintf(
                    'An instrument has exactly one source: an `%s` instrument names %s.',
                    $instrument->source->value,
                    match ($instrument->source) {
                        InstrumentSource::Envelope => 'an envelope and nothing else',
                        InstrumentSource::Imported => 'an imported record and nothing else',
                        InstrumentSource::Recorded => 'no envelope (only, optionally, the document it was recorded with)',
                    },
                ));
            }
        });
    }

    /** How a recorded notice is labelled wherever it appears. */
    public const RECORDED_LABEL = 'Recorded — not signed';

    /** How the instrument's source is labelled wherever it appears. */
    public function sourceLabel(): string
    {
        return match ($this->source) {
            InstrumentSource::Imported => ImportedRecord::LABEL,
            InstrumentSource::Recorded => self::RECORDED_LABEL,
            InstrumentSource::Envelope => 'Signed here',
        };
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

    /**
     * Every move of this instrument between contracts, oldest first.
     *
     * @return HasMany<ContractInstrumentMove, $this>
     */
    public function moves(): HasMany
    {
        return $this->hasMany(ContractInstrumentMove::class, 'instrument_id')->orderBy('id');
    }

    /**
     * The imported record this instrument is, for an `imported` source, or the document a
     * `recorded` notice was kept with.
     *
     * @return BelongsTo<ImportedRecord, $this>
     */
    public function importedRecord(): BelongsTo
    {
        return $this->belongsTo(ImportedRecord::class, 'imported_record_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Str;

/**
 * The ongoing relationship an executed agreement starts (docs/contracts/README.md).
 *
 * A row plus its history. `status` is derived from the instruments, their terms, and the date
 * (`Terms\StatusCalculator`), and written only by `Status\ContractStatusRefresher`; nothing in
 * the application offers a way to set it directly, so the model deliberately has no helper that
 * changes it either. The derived date columns are what that refresh derived, kept for filtering:
 * plain `Y-m-d` strings, never cast to an instant.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property string $title
 * @property list<array{name: string|null, email: string|null}> $counterparties
 * @property string|null $counterparty_search Derived from `counterparties`; never written directly.
 * @property string|null $reference
 * @property ContractStatus $status
 * @property array<string, array{reason: string|null, raised_at: string|null}>|null $flags
 * @property CarbonImmutable|null $ended_at
 * @property string|null $effective_date
 * @property string|null $current_term_end
 * @property string|null $notice_deadline
 * @property string|null $terminates_on
 * @property string|null $ends_on
 * @property CarbonImmutable|null $legal_hold_at
 * @property string|null $legal_hold_reason
 * @property string|null $legal_hold_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Contract extends Model
{
    protected $fillable = [
        'workspace_id',
        'title',
        'counterparties',
        'reference',
        'status',
        'flags',
    ];

    protected function casts(): array
    {
        return [
            'counterparties' => 'array',
            'flags' => 'array',
            'status' => ContractStatus::class,
            'ended_at' => 'immutable_datetime',
            'legal_hold_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $contract): void {
            if (($contract->public_id ?? '') === '') {
                $contract->public_id = (string) Str::ulid();
            }
        });

        // The search column follows the list it is derived from, on every write path that goes
        // through the model, so the two cannot disagree.
        static::saving(static function (self $contract): void {
            if ($contract->isDirty('counterparties') || $contract->counterparty_search === null) {
                $contract->counterparty_search = self::searchTextFor($contract->counterparties ?? []);
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * The contract's history, in order.
     *
     * @return HasMany<ContractInstrument, $this>
     */
    public function instruments(): HasMany
    {
        return $this->hasMany(ContractInstrument::class)->orderBy('sequence');
    }

    /**
     * Every term entry on every instrument the contract holds now, oldest first. Append-only, so
     * this is also the history of who set what. Read through the instruments, because terms
     * follow a moved instrument ({@see ContractTerm::forContract()}).
     *
     * @return HasManyThrough<ContractTerm, ContractInstrument, $this>
     */
    public function terms(): HasManyThrough
    {
        return $this->hasManyThrough(ContractTerm::class, ContractInstrument::class, 'contract_id', 'instrument_id')
            ->orderBy('contract_terms.id');
    }

    /** True while the application's own deletion restriction covers every instrument. */
    public function isUnderLegalHold(): bool
    {
        return $this->legal_hold_at !== null;
    }

    /**
     * The counterparties as one lower-case line each, `name <email>`, for a substring search.
     *
     * @param  list<array{name?: string|null, email?: string|null}>  $counterparties
     */
    public static function searchTextFor(array $counterparties): string
    {
        $lines = [];

        foreach ($counterparties as $party) {
            $lines[] = mb_strtolower(trim(($party['name'] ?? '').' <'.($party['email'] ?? '').'>'));
        }

        return implode("\n", $lines);
    }

    /**
     * The flags currently raised, keyed by flag value.
     *
     * @return array<string, array{reason: string|null, raised_at: string|null}>
     */
    public function raisedFlags(): array
    {
        $flags = $this->flags;

        return is_array($flags) ? $flags : [];
    }
}

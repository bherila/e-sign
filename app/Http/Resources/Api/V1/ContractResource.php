<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\TermsSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A contract. In a list, `instrument_count` stands in for the history; `GET /contracts/{id}`
 * adds `instruments`, in order, each with the terms it carries, plus the effective `terms` (each
 * credited to the instrument that set it) and the append-only `term_history`.
 *
 * `status` is derived, never set (docs/contracts/README.md), and so are the dates beside it:
 * `effective_date`, `current_term_end` (after any automatic renewals), `notice_deadline` (of a
 * term that will renew), `terminates_on` (a recorded termination, past or future) and `ends_on`
 * (when it will stop if nothing else is recorded). All are calendar dates, `YYYY-MM-DD`. `flags` lists what about the
 * history needs a person's attention, each with the reason it was raised. `legal_hold` says
 * whether a hold covers the contract and every instrument in it; who placed it and why are on
 * the audit trail, not on this surface.
 *
 * @mixin Contract
 */
class ContractResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Contract $contract */
        $contract = $this->resource;

        $payload = [
            'id' => $contract->public_id,
            'title' => $contract->title,
            'reference' => $contract->reference,
            'status' => $contract->status->value,
            'counterparties' => array_map(static fn (array $party): array => [
                'name' => $party['name'] ?? null,
                'email' => $party['email'] ?? null,
            ], array_values($contract->counterparties)),
            'flags' => array_map(static fn (string $flag, array $detail): array => [
                'flag' => $flag,
                'reason' => $detail['reason'] ?? null,
                'raised_at' => $detail['raised_at'] ?? null,
            ], array_keys($contract->raisedFlags()), array_values($contract->raisedFlags())),
            'effective_date' => $contract->effective_date,
            'current_term_end' => $contract->current_term_end,
            'notice_deadline' => $contract->notice_deadline,
            'terminates_on' => $contract->terminates_on,
            'ends_on' => $contract->ends_on,
            'ended_at' => $contract->ended_at?->toIso8601String(),
            'legal_hold' => $contract->isUnderLegalHold(),
            'created_at' => $contract->created_at?->toIso8601String(),
            'updated_at' => $contract->updated_at?->toIso8601String(),
        ];

        if ($contract->relationLoaded('instruments')) {
            $payload['instruments'] = array_map(
                static fn (ContractInstrument $instrument): array => ContractInstrumentResource::make($instrument)->resolve($request),
                array_values($contract->instruments->all()),
            );
            $payload['instrument_count'] = count($payload['instruments']);

            if ($contract->relationLoaded('terms')) {
                $payload = $this->withTerms($payload, $contract);
            }
        } else {
            $payload['instrument_count'] = (int) ($contract->getAttribute('instruments_count') ?? 0);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withTerms(array $payload, Contract $contract): array
    {
        $snapshot = TermsSnapshot::of($contract->instruments, $contract->terms, app(ContractClock::class)->timezone());
        $byInstrument = [];

        foreach ($snapshot->instruments as $instrument) {
            $terms = [];

            foreach ($instrument->terms as $name => $value) {
                $field = TermField::tryFrom($name);

                if ($field !== null) {
                    $terms[$field->value] = $field->present($value);
                }
            }

            $byInstrument[$instrument->instrumentId] = $terms === [] ? (object) [] : $terms;
        }

        foreach ($payload['instruments'] as $index => $instrument) {
            $payload['instruments'][$index]['terms'] = $byInstrument[$instrument['id']] ?? (object) [];
        }

        $payload['terms'] = $snapshot->effectiveTerms()->toArray();
        $payload['term_history'] = array_map(static function (ContractTerm $entry): array {
            $field = $entry->termField();
            $instrument = $entry->instrument;

            return [
                'id' => $entry->public_id,
                'change_id' => $entry->change_id,
                'instrument_id' => $instrument?->public_id,
                'instrument_kind' => $instrument?->kind->value,
                'instrument_sequence' => $instrument?->sequence,
                'field' => $entry->field,
                'value' => $field?->present($entry->value) ?? $entry->value,
                'note' => $entry->note,
                // `field_value` when read from a signed agreement's field through its term role
                // (issue #230), with the field it came from; null for a value somebody gave.
                'source' => $entry->source,
                'source_field_id' => $entry->source_field_id,
                'set_at' => $entry->set_at->toIso8601String(),
                'set_by' => ['type' => $entry->set_by_type, 'label' => $entry->set_by_label],
            ];
        }, array_values($contract->terms->all()));

        return $payload;
    }
}

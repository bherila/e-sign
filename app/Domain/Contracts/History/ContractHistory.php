<?php

declare(strict_types=1);

namespace App\Domain\Contracts\History;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Contracts\Lifecycle\InstrumentMover;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractInstrumentMove;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditEvent;
use Illuminate\Database\Eloquent\Builder;

/**
 * A contract's history, in the order it happened: every instrument attached, imported or
 * recorded; every terms change; every status change; flags raised and cleared; instruments moved
 * in and out; legal holds placed and released; envelopes sent against it.
 *
 * ## Read from the audit trail
 *
 * Every one of those is already an audit event written in the transaction that made the change,
 * so the history is a query over `esign_audit_events`, not a second copy of it. Nearly all of them
 * have the contract as their subject. The exception is an instrument's attachment, whose subject
 * is the instrument: it belongs to the history of the contract the instrument was **first**
 * attached to — the contract itself if it never moved, else the source of its first move — so a
 * moved instrument's attachment stays in the history it happened in, and the contract it moved to
 * shows the move instead.
 *
 * That takes two small reads (the instruments here now, and every move into or out of here) and
 * then one indexed query on `(subject_type, subject_id)`, paged by the event id. Each entry is
 * presented from its own payload: no query per row.
 */
final readonly class ContractHistory
{
    /** The actions a contract's history shows, and the entry type each becomes. */
    private const TYPES = [
        ContractRecorder::CONTRACT_CREATED => 'contract_created',
        ContractRecorder::INSTRUMENT_ATTACHED => 'instrument_attached',
        ContractRecorder::LINK_FELL_BACK => 'envelope_link_fell_back',
        ContractRecorder::TERMS_NOT_APPLIED => 'terms_not_applied',
        TermsRecorder::TERMS_SET => 'terms_changed',
        ContractStatusRefresher::STATUS_CHANGED => 'status_changed',
        HistoryFlags::FLAGS_CHANGED => 'flags_changed',
        ContractLegalHold::PLACED => 'legal_hold_placed',
        ContractLegalHold::RELEASED => 'legal_hold_released',
        InstrumentMover::MOVED_OUT => 'instrument_moved_out',
        InstrumentMover::MOVED_IN => 'instrument_moved_in',
        EnvelopeContractLinks::LINKED => 'envelope_linked',
        EnvelopeContractLinks::UNLINKED => 'envelope_unlinked',
    ];

    /**
     * The contract's history events, unordered and unpaged: the caller pages it by id.
     *
     * @return Builder<AuditEvent>
     */
    public function query(Contract $contract): Builder
    {
        $id = (int) $contract->getKey();

        $here = ContractInstrument::query()->where('contract_id', $id)->pluck('id')->map(static fn (mixed $key): int => (int) $key)->all();
        $movedOut = ContractInstrumentMove::query()->where('from_contract_id', $id)->pluck('instrument_id')->map(static fn (mixed $key): int => (int) $key)->all();
        $candidates = array_values(array_unique([...$here, ...$movedOut]));

        // Where each candidate was first attached: the source of its first move, if it ever moved.
        $firstContract = [];

        foreach (ContractInstrumentMove::query()->whereIn('instrument_id', $candidates)->orderBy('id')->get(['instrument_id', 'from_contract_id']) as $move) {
            $firstContract[(int) $move->instrument_id] ??= (int) $move->from_contract_id;
        }

        $attachedHere = array_values(array_filter(
            $candidates,
            static fn (int $instrument): bool => ($firstContract[$instrument] ?? (in_array($instrument, $here, true) ? $id : null)) === $id,
        ));

        return AuditEvent::query()
            ->whereIn('action', array_keys(self::TYPES))
            ->where(static function (Builder $subjects) use ($id, $attachedHere): void {
                $subjects->where(static fn (Builder $own) => $own
                    ->where('subject_type', Contract::class)
                    ->where('subject_id', (string) $id));

                if ($attachedHere !== []) {
                    $subjects->orWhere(static fn (Builder $attached) => $attached
                        ->where('subject_type', ContractInstrument::class)
                        ->whereIn('subject_id', array_map('strval', $attachedHere)));
                }
            });
    }

    /**
     * One history entry from its audit event.
     *
     * @return array{type: string, at: string|null, actor: array{type: string, label: string|null}, summary: string, details: array<string, mixed>}
     */
    public static function present(AuditEvent $event): array
    {
        $type = self::TYPES[$event->action] ?? $event->action;
        /** @var array<string, mixed> $payload */
        $payload = is_array($event->payload) ? $event->payload : [];

        [$type, $summary, $details] = match ($type) {
            'contract_created' => [$type, self::created($payload), array_filter([
                'title' => $payload['title'] ?? null,
                'reference' => $payload['reference'] ?? null,
                'envelope_id' => $payload['from_envelope'] ?? null,
            ], static fn (mixed $value): bool => $value !== null)],
            'instrument_attached' => self::attached($payload),
            'terms_changed' => [$type, self::termsSummary($payload), [
                'instrument_id' => $payload['instrument'] ?? null,
                'instrument_kind' => $payload['instrument_kind'] ?? null,
                'changes' => self::termChanges($payload),
                'note' => $payload['note'] ?? null,
                ...(isset($payload['source']) ? ['source' => $payload['source'], 'fields' => (object) ((array) ($payload['fields'] ?? []))] : []),
            ]],
            'status_changed' => [$type, sprintf('Status changed from %s to %s.', $payload['from'] ?? '?', $payload['to'] ?? '?'), [
                'from' => $payload['from'] ?? null,
                'to' => $payload['to'] ?? null,
                'as_of' => $payload['as_of'] ?? null,
            ]],
            'flags_changed' => [$type, self::flagsSummary($payload), [
                'raised' => array_values((array) ($payload['raised'] ?? [])),
                'cleared' => array_values((array) ($payload['cleared'] ?? [])),
                'flags' => (object) ((array) ($payload['flags'] ?? [])),
            ]],
            'legal_hold_placed' => [$type, 'Legal hold placed.', ['reason' => $payload['reason'] ?? null]],
            'legal_hold_released' => [$type, 'Legal hold released.', ['reason' => $payload['reason'] ?? null]],
            'instrument_moved_out', 'instrument_moved_in' => [$type, self::moveSummary($type, $payload), [
                'instrument_id' => $payload['instrument'] ?? null,
                'kind' => $payload['kind'] ?? null,
                'from_contract_id' => $payload['from_contract'] ?? null,
                'from_contract_title' => $payload['from_contract_title'] ?? null,
                'from_sequence' => $payload['from_sequence'] ?? null,
                'to_contract_id' => $payload['to_contract'] ?? null,
                'to_contract_title' => $payload['to_contract_title'] ?? null,
                'to_sequence' => $payload['to_sequence'] ?? null,
                'reason' => $payload['reason'] ?? null,
            ]],
            'envelope_linked' => [$type, sprintf(
                'An agreement%s was prepared as %s of this contract; it is attached when it is signed.',
                isset($payload['envelope_title']) ? ' (“'.$payload['envelope_title'].'”)' : '',
                self::kindPhrase((string) ($payload['kind'] ?? 'other')),
            ), [
                'envelope_id' => $payload['envelope'] ?? null,
                'kind' => $payload['kind'] ?? null,
                'restates' => $payload['restates'] ?? false,
                'effective_date' => $payload['effective_date'] ?? null,
            ]],
            'envelope_unlinked' => [$type, sprintf(
                'An agreement%s is no longer to be attached to this contract.',
                isset($payload['envelope_title']) ? ' (“'.$payload['envelope_title'].'”)' : '',
            ), ['envelope_id' => $payload['envelope'] ?? null, 'kind' => $payload['kind'] ?? null]],
            'envelope_link_fell_back' => [$type, 'This agreement was sent against a contract that was no longer in this workspace when it was signed, so it started this contract instead.', [
                'envelope_id' => $payload['envelope'] ?? null,
                'instrument_id' => $payload['instrument'] ?? null,
                'kind' => $payload['kind'] ?? null,
            ]],
            'terms_not_applied' => [$type, self::notAppliedSummary($payload), [
                'envelope_id' => $payload['envelope'] ?? null,
                'instrument_id' => $payload['instrument'] ?? null,
                'terms' => (object) ((array) ($payload['terms'] ?? [])),
                'errors' => (object) ((array) ($payload['errors'] ?? [])),
                ...(isset($payload['source']) ? ['source' => $payload['source'], 'skipped' => array_values((array) ($payload['skipped'] ?? []))] : []),
            ]],
            default => [$type, $event->action, []],
        };

        return [
            'type' => $type,
            'at' => $event->created_at?->toIso8601String(),
            'actor' => ['type' => $event->actor_type, 'label' => $event->actor_label],
            'summary' => $summary,
            'details' => $details,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function created(array $payload): string
    {
        return match (true) {
            isset($payload['from_envelope']) => 'Contract started by an agreement signed here.',
            isset($payload['from_import']) => 'Contract started by an import.',
            default => 'Contract started.',
        };
    }

    /**
     * An attachment, by how the instrument arrived.
     *
     * @param  array<string, mixed>  $payload
     * @return array{string, string, array<string, mixed>}
     */
    private static function attached(array $payload): array
    {
        $kind = (string) ($payload['kind'] ?? 'other');
        $name = self::instrumentName($kind, $payload['sequence'] ?? null);
        $source = (string) ($payload['source'] ?? 'envelope');

        $details = array_filter([
            'instrument_id' => $payload['instrument'] ?? null,
            'kind' => $kind,
            'restates' => $payload['restates'] ?? false,
            'sequence' => $payload['sequence'] ?? null,
            'source' => $source,
            'envelope_id' => $payload['envelope'] ?? null,
            'imported_record_id' => $payload['imported_record'] ?? null,
            'reason' => $payload['reason'] ?? null,
            'executed_at' => $payload['executed_at'] ?? null,
            'effective_at' => $payload['effective_at'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        return match ($source) {
            'imported' => ['instrument_imported', ucfirst($name).' imported — not executed here.', $details],
            'recorded' => ['notice_recorded', ucfirst($name).' recorded — not signed'.(isset($payload['reason']) ? ': '.$payload['reason'] : '.'), $details],
            default => ['instrument_attached', ucfirst($name).' signed here'.(isset($payload['envelope_title']) ? ' (“'.$payload['envelope_title'].'”)' : '').'.', $details],
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, array{from: string|bool|int|null, to: string|bool|int|null, was_set: bool}>
     */
    private static function termChanges(array $payload): array
    {
        $changes = [];

        foreach ((array) ($payload['changes'] ?? []) as $name => $change) {
            $field = TermField::tryFrom((string) $name);
            $change = (array) $change;

            $changes[(string) $name] = [
                'from' => $field?->present(isset($change['from']) ? (string) $change['from'] : null) ?? ($change['from'] ?? null),
                'to' => $field?->present(isset($change['to']) ? (string) $change['to'] : null) ?? ($change['to'] ?? null),
                'was_set' => (bool) ($change['was_set'] ?? false),
            ];
        }

        ksort($changes);

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function termsSummary(array $payload): string
    {
        $parts = [];

        foreach (self::termChanges($payload) as $name => $change) {
            $label = TermField::tryFrom($name)?->label() ?? $name;
            $to = $change['to'];
            $parts[] = sprintf('%s %s', $label, match (true) {
                $to === null => 'cleared',
                is_bool($to) => $to ? 'yes' : 'no',
                default => (string) $to,
            });
        }

        return sprintf(
            'Terms set on the %s%s: %s.',
            mb_strtolower(self::kindLabel((string) ($payload['instrument_kind'] ?? 'other'))),
            ($payload['source'] ?? null) === ContractTerm::SOURCE_FIELD_VALUE ? ' from signed field values' : '',
            $parts === [] ? 'no change' : implode(', ', $parts),
        );
    }

    /**
     * A term the recorder could not record: the termination date a sender gave, or (issue #230)
     * values read from the signed agreement's fields.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function notAppliedSummary(array $payload): string
    {
        if (($payload['source'] ?? null) !== 'field_values') {
            return 'The termination was attached, but its effective date was not recorded as a term: the contract\'s terms make it impossible. Record it by hand.';
        }

        $labels = array_map(
            static fn (mixed $name): string => mb_strtolower(TermField::tryFrom((string) $name)?->label() ?? (string) $name),
            array_keys((array) ($payload['terms'] ?? [])),
        );

        return sprintf(
            'The agreement was attached, but %s from its signed fields %s not recorded. Record %s by hand if %s.',
            $labels === [] ? 'some terms' : implode(', ', $labels),
            count($labels) === 1 ? 'was' : 'were',
            count($labels) === 1 ? 'it' : 'them',
            count($labels) === 1 ? 'it applies' : 'they apply',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function flagsSummary(array $payload): string
    {
        $raised = array_map('strval', (array) ($payload['raised'] ?? []));
        $cleared = array_map('strval', (array) ($payload['cleared'] ?? []));
        $parts = [];

        if ($raised !== []) {
            $parts[] = 'raised '.implode(', ', $raised);
        }

        if ($cleared !== []) {
            $parts[] = 'cleared '.implode(', ', $cleared);
        }

        return $parts === [] ? 'Flag reasons updated.' : 'Flags '.implode('; ', $parts).'.';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function moveSummary(string $type, array $payload): string
    {
        $name = self::instrumentName((string) ($payload['kind'] ?? 'other'), null);

        return $type === 'instrument_moved_out'
            ? sprintf('%s (#%s) moved out to “%s”: %s', ucfirst($name), (string) ($payload['from_sequence'] ?? '?'), (string) ($payload['to_contract_title'] ?? ''), (string) ($payload['reason'] ?? ''))
            : sprintf('%s moved in from “%s” as #%s: %s', ucfirst($name), (string) ($payload['from_contract_title'] ?? ''), (string) ($payload['to_sequence'] ?? '?'), (string) ($payload['reason'] ?? ''));
    }

    private static function instrumentName(string $kind, mixed $sequence): string
    {
        $label = mb_strtolower(self::kindLabel($kind));

        return is_int($sequence) ? sprintf('%s (#%d)', $label, $sequence) : $label;
    }

    private static function kindPhrase(string $kind): string
    {
        $label = mb_strtolower(self::kindLabel($kind));

        return (in_array($label[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ').$label;
    }

    private static function kindLabel(string $kind): string
    {
        return InstrumentKind::tryFrom($kind)?->label() ?? $kind;
    }
}

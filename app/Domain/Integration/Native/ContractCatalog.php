<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Identity\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

/**
 * A workspace's contracts, newest first, for the native API and the contracts page alike — the
 * same arrangement {@see EnvelopeCatalog} has for envelopes.
 *
 * Read-only and constrained by workspace before anything else: another tenant's contract is not
 * filtered out of a result, it was never in the query, and looking one up by id is a 404.
 *
 * Filters:
 *
 * - `status`: a comma-separated list; an unknown status is refused naming the alternatives.
 * - `reference`: exact match on the workspace's own contract reference.
 * - `counterparty`: a case-insensitive substring of any counterparty's name or address, matched
 *   against `contracts.counterparty_search` and escaped for `LIKE` with `ESCAPE '!'` so `%` and
 *   `_` mean themselves.
 * - `expiring_before`: a date (`Y-m-d`, inclusive). Contracts that have not ended and either will
 *   stop on or before it (`ends_on`: a term end that will not renew, or a termination), or have a
 *   notice deadline between today and it. Read from the columns the status refresh derives, so it
 *   is as current as the last refresh — which runs on every term change and daily.
 */
final readonly class ContractCatalog
{
    public const MAX_SEARCH_LENGTH = 100;

    public function __construct(private ContractClock $clock) {}

    /**
     * @param  list<ContractStatus>  $statuses  Empty means every status.
     */
    public function list(
        Workspace $workspace,
        array $statuses,
        ?string $reference,
        ?string $counterparty,
        ?string $cursor,
        int $limit,
        ?TermDate $expiringBefore = null,
    ): Page {
        $query = Contract::query()
            ->where('workspace_id', $workspace->getKey())
            ->withCount('instruments');

        if ($statuses !== []) {
            $query->whereIn('status', array_map(static fn (ContractStatus $status): string => $status->value, $statuses));
        }

        $reference = trim((string) $reference);

        if ($reference !== '') {
            $query->where('reference', $reference);
        }

        $term = mb_strtolower(trim((string) $counterparty));

        if ($term !== '') {
            $pattern = '%'.self::escapeLike(mb_substr($term, 0, self::MAX_SEARCH_LENGTH)).'%';
            $query->whereRaw("contracts.counterparty_search LIKE ? ESCAPE '!'", [$pattern]);
        }

        if ($expiringBefore !== null) {
            $this->whereExpiringBefore($query, $expiringBefore);
        }

        return Page::keyset($query, $cursor, $limit, newestFirst: true);
    }

    /**
     * @param  Builder<Contract>  $query
     */
    private function whereExpiringBefore(Builder $query, TermDate $before): void
    {
        $today = $this->clock->today()->value;

        $query->whereNotIn('status', [ContractStatus::Expired->value, ContractStatus::Terminated->value, ContractStatus::Superseded->value])
            ->where(static fn (Builder $dates) => $dates
                ->where(static fn (Builder $ends) => $ends->whereNotNull('ends_on')->where('ends_on', '<=', $before->value))
                ->orWhere(static fn (Builder $notice) => $notice->whereNotNull('notice_deadline')
                    ->where('notice_deadline', '>=', $today)
                    ->where('notice_deadline', '<=', $before->value)));
    }

    /**
     * Parse an `expiring_before` filter.
     *
     * @throws ApiException `validation_failed` for anything but a real `Y-m-d` date.
     */
    public static function parseDate(?string $value): ?TermDate
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return TermDate::tryParse($value) ?? throw ApiException::of(
            ErrorCode::ValidationFailed,
            'expiring_before must be a date written as YYYY-MM-DD.',
            ['fields' => ['expiring_before' => ['Use a date written as YYYY-MM-DD.']]],
        );
    }

    /**
     * One contract with its instruments in order, inside the workspace.
     *
     * @throws ApiException `not_found` for an id that is another tenant's or nobody's.
     */
    public function find(Workspace $workspace, string $publicId): Contract
    {
        $contract = Contract::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('public_id', $publicId)
            ->with(['instruments.envelope', 'instruments.importedRecord', 'terms.instrument'])
            ->first();

        if (! $contract instanceof Contract) {
            throw ApiException::notFound('contract');
        }

        return $contract;
    }

    /**
     * Parse a comma-separated `status` filter. An unknown status is refused naming the
     * alternatives, never ignored: a filter that silently matched everything would answer a
     * different question from the one asked.
     *
     * @return list<ContractStatus>
     *
     * @throws ApiException
     */
    public static function parseStatuses(?string $value): array
    {
        $statuses = [];
        $unknown = [];

        foreach (array_filter(array_map('trim', explode(',', (string) $value)), static fn (string $part): bool => $part !== '') as $part) {
            $status = ContractStatus::tryFrom($part);

            if ($status === null) {
                $unknown[] = $part;

                continue;
            }

            $statuses[$status->value] = $status;
        }

        if ($unknown !== []) {
            throw ApiException::of(
                ErrorCode::ValidationFailed,
                'Unknown contract status '.implode(', ', $unknown).'. Use one or more of '
                .implode(', ', ContractStatus::values()).'.',
                ['fields' => ['status' => ['Unknown contract status.']]],
            );
        }

        return array_values($statuses);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}

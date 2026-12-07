<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * A workspace's envelopes, newest first, for the native API's list and the sender's agreements
 * page alike.
 *
 * Read-only, and constrained by workspace before anything else, exactly like every other lookup
 * on these surfaces: another tenant's envelopes are not filtered out of the result, they were
 * never in the query.
 *
 * Search matches the title and the parties' names and addresses as plain substrings. The date
 * ranges are half-open (from inclusive, before exclusive), so consecutive ranges neither overlap
 * nor leave a gap, and `recipient_email` is an exact address rather than a substring. The term is
 * escaped for `LIKE` with an explicit `ESCAPE '!'` (SQLite has no default escape character and
 * MySQL's backslash default is not portable), so `%` and `_` in it mean themselves.
 */
final readonly class EnvelopeCatalog
{
    public const MAX_SEARCH_LENGTH = 100;

    /**
     * @param  list<EnvelopeState>  $states  Empty means every state.
     * @param  CarbonImmutable|null  $createdFrom  Inclusive lower bound on when the envelope was created.
     * @param  CarbonImmutable|null  $createdBefore  Exclusive upper bound on the same.
     * @param  CarbonImmutable|null  $completedFrom  Inclusive lower bound on when it completed. Any
     *                                               completion bound leaves out an envelope that has not completed.
     * @param  CarbonImmutable|null  $completedBefore  Exclusive upper bound on the same.
     * @param  string|null  $recipientEmail  Exactly one recipient's address, compared case-insensitively.
     */
    public function list(
        Workspace $workspace,
        array $states,
        ?string $search,
        ?string $cursor,
        int $limit,
        ?CarbonImmutable $createdFrom = null,
        ?CarbonImmutable $createdBefore = null,
        ?CarbonImmutable $completedFrom = null,
        ?CarbonImmutable $completedBefore = null,
        ?string $recipientEmail = null,
    ): Page {
        $query = Envelope::query()
            ->where('workspace_id', $workspace->getKey())
            ->with('recipients');

        if ($states !== []) {
            $query->whereIn('state', array_map(static fn (EnvelopeState $state): string => $state->value, $states));
        }

        if ($createdFrom !== null) {
            $query->where('envelopes.created_at', '>=', self::atStoredPrecision($createdFrom));
        }

        if ($createdBefore !== null) {
            $query->where('envelopes.created_at', '<', self::atStoredPrecision($createdBefore));
        }

        if ($completedFrom !== null) {
            $query->where('envelopes.completed_at', '>=', self::atStoredPrecision($completedFrom));
        }

        if ($completedBefore !== null) {
            $query->where('envelopes.completed_at', '<', self::atStoredPrecision($completedBefore));
        }

        $email = mb_strtolower(trim((string) $recipientEmail));

        if ($email !== '') {
            $query->whereHas('recipients', static function (Builder $recipients) use ($email): void {
                $recipients->whereRaw('LOWER(envelope_recipients.email) = ?', [$email]);
            });
        }

        $term = trim((string) $search);

        if ($term !== '') {
            $pattern = '%'.self::escapeLike(mb_substr($term, 0, self::MAX_SEARCH_LENGTH)).'%';

            $query->where(static function (Builder $where) use ($pattern): void {
                $where->whereRaw("envelopes.title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('recipients', static function (Builder $recipients) use ($pattern): void {
                        $recipients->whereRaw("envelope_recipients.name LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("envelope_recipients.email LIKE ? ESCAPE '!'", [$pattern]);
                    });
            });
        }

        return Page::keyset($query, $cursor, $limit, newestFirst: true);
    }

    /**
     * Parse a comma-separated `state` filter. An unknown state is refused naming the
     * alternatives, never ignored: a filter that silently matched everything would answer a
     * different question from the one asked.
     *
     * @return list<EnvelopeState>
     *
     * @throws ApiException
     */
    public static function parseStates(?string $value): array
    {
        $states = [];
        $unknown = [];

        foreach (array_filter(array_map('trim', explode(',', (string) $value)), static fn (string $part): bool => $part !== '') as $part) {
            $state = EnvelopeState::tryFrom($part);

            if ($state === null) {
                $unknown[] = $part;

                continue;
            }

            $states[$state->value] = $state;
        }

        if ($unknown !== []) {
            throw ApiException::of(
                ErrorCode::ValidationFailed,
                'Unknown envelope state '.implode(', ', $unknown).'. Use one or more of '
                .implode(', ', array_map(static fn (EnvelopeState $state): string => $state->value, EnvelopeState::cases())).'.',
                ['fields' => ['state' => ['Unknown envelope state.']]],
            );
        }

        return array_values($states);
    }

    /**
     * One bound of a date range filter: a date (`2026-12-01`, midnight UTC) or an RFC 3339
     * date-time with its offset (`2026-12-01T09:30:00-05:00`). Anything else is a `422` naming
     * the parameter, never a filter quietly dropped.
     *
     * @throws ApiException
     */
    public static function parseInstant(string $parameter, ?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC')
            : (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/Di', $value) === 1
                ? self::dateTime($value)
                : null);

        // `2026-02-31` and `T25:00` parse by rolling over into the next day or month. Reading
        // the value back in its own offset is what tells a real instant from an overflow.
        if ($date instanceof CarbonImmutable && $date->format('Y-m-d\TH:i') !== strtoupper(substr($value.'T00:00', 0, 16))) {
            $date = null;
        }

        if (! $date instanceof CarbonImmutable) {
            throw ApiException::of(
                ErrorCode::ValidationFailed,
                $parameter.' must be a date (YYYY-MM-DD) or an RFC 3339 date-time with its offset.',
                ['fields' => [$parameter => ['Use YYYY-MM-DD or an RFC 3339 date-time such as 2026-12-01T09:30:00Z.']]],
            );
        }

        return $date->utc();
    }

    /**
     * A bound at the stored columns' precision, whole seconds. A fractional bound is rounded
     * up to the next second: for a whole-second value `v`, `v >= x` and `v < x` hold exactly
     * when they hold for the ceiling of `x`. Binding `x` as it is would let the database's
     * `Y-m-d H:i:s` format truncate it instead, which moves a row at that second to the wrong
     * side of the boundary.
     */
    private static function atStoredPrecision(CarbonImmutable $bound): CarbonImmutable
    {
        return $bound->microsecond === 0 ? $bound : $bound->startOfSecond()->addSecond();
    }

    private static function dateTime(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Database\Eloquent\Builder;

/**
 * A workspace's envelopes, newest first, for the native API's list and the sender's agreements
 * page alike.
 *
 * Read-only, and constrained by workspace before anything else, exactly like every other lookup
 * on these surfaces: another tenant's envelopes are not filtered out of the result, they were
 * never in the query.
 *
 * Search matches the title and the parties' names and addresses as plain substrings. The term is
 * escaped for `LIKE` with an explicit `ESCAPE '!'` (SQLite has no default escape character and
 * MySQL's backslash default is not portable), so `%` and `_` in it mean themselves.
 */
final readonly class EnvelopeCatalog
{
    public const MAX_SEARCH_LENGTH = 100;

    /**
     * @param  list<EnvelopeState>  $states  Empty means every state.
     */
    public function list(
        Workspace $workspace,
        array $states,
        ?string $search,
        ?string $cursor,
        int $limit,
    ): Page {
        $query = Envelope::query()
            ->where('workspace_id', $workspace->getKey())
            ->with('recipients');

        if ($states !== []) {
            $query->whereIn('state', array_map(static fn (EnvelopeState $state): string => $state->value, $states));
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

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Enums\TermField;

/**
 * A CSV manifest read into the same lines a JSON manifest carries.
 *
 * The first row names the columns: the JSON line's own keys (`kind`, `executed_date`,
 * `contract_reference`, `document_id`, `source_system`, `source_id`, ...), `terms.<field>` for a
 * term, and `counterparties` as `Name <email>` entries separated by `;`. An empty cell is a value
 * that was not given — so a CSV line cannot record a term as null; use JSON for that. A column this
 * does not know is refused rather than ignored, because a misspelt `efective_date` silently
 * dropped is a wrong history.
 */
final class ManifestReader
{
    private const COLUMNS = [
        'kind', 'restates', 'executed_date', 'effective_date', 'contract_id', 'contract_reference', 'title',
        'counterparties', 'document_id', 'file_name', 'source_system', 'source_id', 'source_hash',
        'source_hash_algorithm', 'note',
    ];

    /**
     * @return list<array<string, mixed>>
     *
     * @throws InvalidImport
     */
    public static function fromCsv(string $csv): array
    {
        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw InvalidImport::field('manifest', 'The CSV could not be read.');
        }

        // A byte order mark from a spreadsheet export would otherwise stick to the first column name.
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv);
        rewind($stream);

        $header = fgetcsv($stream, escape: '');

        if (! is_array($header) || $header === [null]) {
            fclose($stream);

            throw InvalidImport::field('manifest', 'The CSV is empty. Its first row names the columns.');
        }

        $header = array_map(static fn (mixed $name): string => trim((string) $name), $header);
        $unknown = array_values(array_filter(
            $header,
            static fn (string $name): bool => ! in_array($name, self::COLUMNS, true)
                && ! (str_starts_with($name, 'terms.') && TermField::tryFrom(substr($name, 6)) !== null),
        ));

        if ($unknown !== []) {
            fclose($stream);

            throw InvalidImport::field('manifest', 'Unknown column '.implode(', ', $unknown).'. Columns are '
                .implode(', ', self::COLUMNS).', and terms.<field> for '.implode(', ', TermField::values()).'.');
        }

        $lines = [];

        while (($row = fgetcsv($stream, escape: '')) !== false) {
            if ($row === [null]) {
                continue; // A blank line.
            }

            if (count($lines) >= ManifestImporter::MAX_LINES) {
                fclose($stream);

                throw InvalidImport::field('lines', 'A manifest has at most '.ManifestImporter::MAX_LINES.' lines; split this one.');
            }

            $line = [];

            foreach ($header as $position => $name) {
                $value = trim((string) ($row[$position] ?? ''));

                if ($value === '') {
                    continue;
                }

                if (str_starts_with($name, 'terms.')) {
                    $line['terms'][substr($name, 6)] = $value;
                } elseif ($name === 'counterparties') {
                    $line['counterparties'] = self::counterparties($value);
                } else {
                    $line[$name] = $value;
                }
            }

            $lines[] = $line;
        }

        fclose($stream);

        return $lines;
    }

    /**
     * `Name <email>; Other Name <other@example.test>; just@example.test; Just A Name`.
     *
     * @return list<array{name: string|null, email: string|null}>
     */
    private static function counterparties(string $value): array
    {
        $parties = [];

        foreach (explode(';', $value) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            if (preg_match('/^(.*)<([^<>]+)>$/D', $entry, $match) === 1) {
                $name = trim($match[1]);
                $parties[] = ['name' => $name === '' ? null : $name, 'email' => trim($match[2])];
            } elseif (str_contains($entry, '@')) {
                $parties[] = ['name' => null, 'email' => $entry];
            } else {
                $parties[] = ['name' => $entry, 'email' => null];
            }
        }

        return $parties;
    }
}

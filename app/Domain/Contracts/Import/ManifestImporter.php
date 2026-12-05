<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use Throwable;

/**
 * A bulk import: many documents already uploaded, each line one {@see ContractImporter} call.
 *
 * - **Lines sharing a contract reference become one contract.** The group takes its title and
 *   counterparties from its original line, or else the first line that names them, so they need
 *   to be written once; a line that names its own keeps them. Lines are imported in executed-date
 *   order, then effective-date order, then manifest order, and the importer places each in date
 *   order in the contract's history whatever order they arrive in.
 * - **Each line reports its own outcome.** One line failing does not stop the others; its
 *   result says why. A line whose contract could not be started does not take the rest of its
 *   group down either: the next line in the group starts the contract instead.
 * - **Re-running changes nothing.** Every line is idempotent on its source system and source id,
 *   so a manifest sent twice answers `already_imported` for every line the first run imported.
 *
 * Synchronous and bounded by {@see MAX_LINES}: every line's document is already stored, so a line
 * costs a few rows and no bytes moved.
 */
final readonly class ManifestImporter
{
    public const MAX_LINES = 200;

    public const MANIFEST_IMPORTED = 'contracts.manifest_imported';

    public function __construct(
        private ContractImporter $importer,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<ManifestLineResult> In manifest order.
     */
    public function import(Workspace $workspace, array $lines, AuditActor $actor): array
    {
        if (count($lines) > self::MAX_LINES) {
            throw InvalidImport::field('lines', 'A manifest has at most '.self::MAX_LINES.' lines; split this one.');
        }

        if ($lines === []) {
            throw InvalidImport::field('lines', 'The manifest has no lines.');
        }

        $results = [];
        $groups = [];

        foreach (array_values($lines) as $index => $line) {
            $source = [
                'system' => is_string($line['source_system'] ?? null) ? $line['source_system'] : null,
                'id' => is_scalar($line['source_id'] ?? null) ? (string) $line['source_id'] : null,
            ];

            try {
                $request = ImportRequestParser::parse($line, allowInline: false);
            } catch (InvalidImport $invalid) {
                $results[$index] = new ManifestLineResult($index + 1, $source, error: $invalid);

                continue;
            }

            $key = match (true) {
                $request->contractReference !== null => 'reference:'.$request->contractReference,
                $request->contractId !== null => 'id:'.$request->contractId,
                default => 'line:'.$index,
            };

            $groups[$key][$index] = [$request, $source];
        }

        foreach ($groups as $members) {
            [$title, $counterparties] = self::groupDetails(array_column($members, 0));

            uksort($members, static function (int $a, int $b) use ($members): int {
                $first = $members[$a][0];
                $second = $members[$b][0];

                return [$first->executedOn->value, ($first->effectiveOn ?? $first->executedOn)->value, $a]
                    <=> [$second->executedOn->value, ($second->effectiveOn ?? $second->executedOn)->value, $b];
            });

            foreach ($members as $index => [$request, $source]) {
                try {
                    $outcome = $this->importer->import($workspace, $request->withContractDetails($title, $counterparties), $actor);
                    $results[$index] = new ManifestLineResult($index + 1, $source, outcome: $outcome);
                } catch (Throwable $error) {
                    $results[$index] = new ManifestLineResult($index + 1, $source, error: $error);
                }
            }
        }

        ksort($results);
        $results = array_values($results);

        $counts = [];

        foreach ($results as $result) {
            $key = $result->outcome?->outcome ?? 'error';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        if (array_diff(array_keys($counts), [ImportOutcome::ALREADY_IMPORTED, 'error']) !== []) {
            $this->audit->record($actor, self::MANIFEST_IMPORTED, $workspace, [
                'workspace_id' => $workspace->getKey(),
                'lines' => count($results),
                'outcomes' => $counts,
            ]);
        }

        return $results;
    }

    /**
     * The title and counterparties a group's contract is started with.
     *
     * @param  list<ImportRequest>  $requests
     * @return array{string|null, list<array{name: string|null, email: string|null}>}
     */
    private static function groupDetails(array $requests): array
    {
        $ordered = array_merge(
            array_filter($requests, static fn (ImportRequest $request): bool => $request->kind === InstrumentKind::Original),
            $requests,
        );

        $title = null;
        $counterparties = [];

        foreach ($ordered as $request) {
            $title ??= $request->title;

            if ($counterparties === [] && $request->counterparties !== []) {
                $counterparties = $request->counterparties;
            }
        }

        return [$title, $counterparties];
    }
}

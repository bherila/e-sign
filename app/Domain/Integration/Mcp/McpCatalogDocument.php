<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use LogicException;
use stdClass;

/**
 * The tool catalog section of docs/api/mcp-v1.md, generated from the tool definitions.
 *
 * The page is hand-written except between its two markers, which hold exactly what
 * {@see render()} returns. A test compares the two, so a tool changed without its documentation
 * fails CI the way a route added without an OpenAPI entry does; run it with
 * `UPDATE_MCP_CATALOG=1` to rewrite the section from the code.
 */
final readonly class McpCatalogDocument
{
    public const PATH = 'docs/api/mcp-v1.md';

    public const START = '<!-- mcp-tool-catalog:start (generated; edit app/Domain/Integration/Mcp/McpToolCatalog.php, then run the test with UPDATE_MCP_CATALOG=1) -->';

    public const END = '<!-- mcp-tool-catalog:end -->';

    public function __construct(private McpToolCatalog $catalog) {}

    /**
     * The section between the markers, markers excluded.
     */
    public function render(): string
    {
        $lines = [
            '',
            '',
            '| Tool | Scope | Kind | Calls |',
            '|---|---|---|---|',
        ];

        foreach ($this->catalog->tools() as $name => $tool) {
            $lines[] = sprintf(
                '| [`%s`](#%s) | `%s` | %s | %s |',
                $name,
                $name,
                implode('`, `', $tool->operation->requirement->scopes),
                self::kind($tool),
                implode('<br>', [
                    '`'.$tool->rest()->method.' /api/v1'.$tool->rest()->path.'`',
                    ...array_map(
                        static fn (string $path): string => '`GET /api/v1'.$path.'`',
                        array_column($tool->embeds, 'path'),
                    ),
                ]),
            );
        }

        foreach ($this->catalog->tools() as $name => $tool) {
            $definition = $this->catalog->definition($tool);

            $lines[] = '';
            $lines[] = '### '.$name;
            $lines[] = '';
            $lines[] = sprintf(
                '**%s.** Scope `%s`. REST operation `%s`.',
                $tool->operation->title,
                implode('`, `', $tool->operation->requirement->scopes),
                $tool->operation->id,
            );
            $lines[] = '';
            $lines[] = self::oneLine((string) $definition->description);
            $lines[] = '';

            if ($tool->writes()) {
                $lines[] = self::hints($tool);
                $lines[] = '';
            }

            $lines = [...$lines, ...self::arguments($definition->inputSchema)];
            $lines[] = '';
            $lines[] = self::result($tool);
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * The document with its catalog section replaced by {@see render()}.
     */
    public function rewrite(string $document): string
    {
        $start = strpos($document, self::START);
        $end = strpos($document, self::END);

        if ($start === false || $end === false || $end < $start) {
            throw new LogicException(self::PATH.' has no tool catalog markers.');
        }

        return substr($document, 0, $start + strlen(self::START))
            .$this->render()
            .substr($document, $end);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function arguments(array $schema): array
    {
        $properties = $schema['properties'] ?? [];
        $properties = $properties instanceof stdClass ? get_object_vars($properties) : (array) $properties;

        if ($properties === []) {
            return ['No arguments: send `{}`.'];
        }

        $required = (array) ($schema['required'] ?? []);
        $lines = [
            '| Argument | Type | Required | Meaning |',
            '|---|---|---|---|',
        ];

        foreach ($properties as $name => $property) {
            $property = (array) $property;
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s |',
                $name,
                self::type($property),
                in_array($name, $required, true) ? 'yes' : 'no',
                str_replace('|', '\|', self::oneLine((string) ($property['description'] ?? ''))),
            );
        }

        return $lines;
    }

    private static function kind(McpTool $tool): string
    {
        return match (true) {
            ! $tool->writes() => 'read',
            $tool->sends() => 'write, **send**',
            default => 'write',
        };
    }

    /**
     * What a write tool's annotations tell a client, and whether the workspace setting gates it.
     */
    private static function hints(McpTool $tool): string
    {
        $effect = $tool->operation->effect;
        $hints = [
            $effect->destructive() ? 'destructive' : 'not destructive',
            $effect->openWorld() ? 'reaches people outside the workspace' : 'changes only this workspace\'s records',
            'retried safely with the same `idempotency_key`',
        ];

        $line = 'Write: '.implode('; ', $hints).'.';

        if ($tool->asks()) {
            $line .= ' **Send**: sends while this connection may send; otherwise it asks a person to approve the send and '
                .'answers `approval: pending` (see "Sending").';
        } elseif ($tool->sends()) {
            $line .= ' **Send**: offered only while this connection may send (see "Sending"); otherwise not listed, and a '
                .'call is refused with `agent_send_disabled`.';
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $property
     */
    private static function type(array $property): string
    {
        if (isset($property['oneOf'])) {
            return implode(' or ', array_map(static fn (mixed $option): string => self::type((array) $option), (array) $property['oneOf']));
        }

        $types = (array) ($property['type'] ?? 'any');

        if (count($types) > 1) {
            return implode(' or ', array_map(
                static fn (mixed $type): string => self::type([...$property, 'type' => $type]),
                $types,
            ));
        }

        $type = (string) ($types[0] ?? 'any');

        if ($type === 'null') {
            return 'null';
        }

        if ($type === 'array') {
            $items = (array) ($property['items'] ?? []);
            $enum = (array) ($items['enum'] ?? []);

            return $enum === []
                ? 'list of '.($items['type'] ?? 'any')
                : 'list of `'.implode('`, `', $enum).'`';
        }

        if ($type === 'integer' && isset($property['minimum'], $property['maximum'])) {
            return sprintf('integer, %d to %d', $property['minimum'], $property['maximum']);
        }

        if ($type === 'string' && isset($property['enum'])) {
            return '`'.implode('`, `', array_filter((array) $property['enum'], is_string(...))).'`';
        }

        if ($type === 'string' && isset($property['pattern'])) {
            return str_contains((string) $property['pattern'], '\\d{4}') ? 'date' : 'ULID';
        }

        return $type;
    }

    private static function result(McpTool $tool): string
    {
        $result = sprintf(
            'Returns the JSON of `%s /api/v1%s` (OpenAPI `%s`)',
            $tool->rest()->method,
            $tool->rest()->path,
            $tool->operation->id,
        );

        $additions = [
            ...array_map(
                static fn (array $embed): string => sprintf(
                    '`%s`, the `data` of `GET /api/v1%s`',
                    $embed['property'],
                    $embed['path'],
                ),
                $tool->embeds,
            ),
            ...array_map(
                static fn (string $property, string $meaning): string => sprintf('`%s` (%s)', $property, rtrim($meaning, '.')),
                array_keys($tool->facts),
                array_values($tool->facts),
            ),
        ];

        return $additions === []
            ? $result.', unchanged.'
            : $result.', with '.implode(' and ', $additions).'.';
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}

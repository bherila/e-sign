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
            '| Tool | Scope | Calls |',
            '|---|---|---|',
        ];

        foreach ($this->catalog->tools() as $name => $tool) {
            $lines[] = sprintf(
                '| [`%s`](#%s) | `%s` | %s |',
                $name,
                $name,
                implode('`, `', $tool->operation->requirement->scopes),
                implode('<br>', array_map(
                    static fn (string $path): string => '`GET /api/v1'.$path.'`',
                    [$tool->rest()->path, ...array_column($tool->embeds, 'path')],
                )),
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

    /**
     * @param  array<string, mixed>  $property
     */
    private static function type(array $property): string
    {
        $type = (string) ($property['type'] ?? 'any');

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

        if (isset($property['pattern'])) {
            return 'ULID';
        }

        return $type;
    }

    private static function result(McpTool $tool): string
    {
        $result = sprintf(
            'Returns the JSON of `GET /api/v1%s` (OpenAPI `%s`)',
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
                static fn (string $property, array $constant): string => sprintf(
                    '`%s`, always `%s`',
                    $property,
                    json_encode($constant['value'], JSON_THROW_ON_ERROR),
                ),
                array_keys($tool->constants),
                array_values($tool->constants),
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

<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Integration\Mcp\McpCatalogDocument;
use Tests\TestCase;

/**
 * The tool catalog in docs/api/mcp-v1.md is the one the code declares.
 *
 * The same guarantee the OpenAPI contract test gives REST: a tool added, renamed, rescoped or
 * re-described without its documentation fails here. Run with `UPDATE_MCP_CATALOG=1` to rewrite
 * the generated section from the code instead.
 */
class McpCatalogDocumentTest extends TestCase
{
    public function test_the_documented_tool_catalog_is_the_declared_one(): void
    {
        $path = base_path(McpCatalogDocument::PATH);
        $document = (string) file_get_contents($path);
        $expected = app(McpCatalogDocument::class)->rewrite($document);

        if (getenv('UPDATE_MCP_CATALOG') === '1' && $expected !== $document) {
            file_put_contents($path, $expected);
            $document = $expected;
        }

        $this->assertSame($expected, $document, sprintf(
            '%s is out of date. Run: UPDATE_MCP_CATALOG=1 php artisan test --filter=McpCatalogDocumentTest',
            McpCatalogDocument::PATH,
        ));
    }
}

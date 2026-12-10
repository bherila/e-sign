<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Mcp\McpTool;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Domain\Integration\Native\OpenApiDocument;
use App\Http\Middleware\Api\ApiIdempotency;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\IdempotencyKey;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use Bherila\McpLaravelBridge\Capabilities\WriteSafety;
use Bherila\McpLaravelBridge\OpenApi\SchemaCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use stdClass;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * The tool catalog's contract: what each tool is called, what it accepts, what it returns, and
 * that every one of those is the REST operation's own.
 */
class McpToolCatalogTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    private const TOOLS = [
        'whoami' => ['getPrincipal', 'mcp:use'],
        'list_envelopes' => ['listEnvelopes', 'envelopes:read'],
        'get_envelope' => ['getEnvelope', 'envelopes:read'],
        'get_envelope_events' => ['listEnvelopeEvents', 'envelopes:read'],
        'get_envelope_download_links' => ['getEnvelopeDownloadLinks', 'envelopes:read'],
        'list_templates' => ['listTemplates', 'templates:read'],
        'get_template' => ['getTemplate', 'templates:read'],
        'list_contracts' => ['listContracts', 'contracts:read'],
        'get_contract' => ['getContract', 'contracts:read'],
        'get_contract_history' => ['getContractHistory', 'contracts:read'],
        'create_draft_from_template' => ['createEnvelope', 'envelopes:write'],
        'update_draft' => ['updateEnvelope', 'envelopes:write'],
        'send_envelope' => ['sendEnvelope', 'envelopes:write'],
        'cancel_envelope' => ['cancelEnvelope', 'envelopes:write'],
        'resend_invitation' => ['resendEnvelopeInvitation', 'envelopes:write'],
        'set_contract_terms' => ['setContractTerms', 'contracts:write'],
        'record_contract_notice' => ['recordContractNotice', 'contracts:write'],
        'request_upload_url' => ['requestContractImportUpload', 'contracts:write'],
        'import_agreement' => ['importContractDocument', 'contracts:write'],
    ];

    /**
     * Each write tool's effect, whether it reaches a person (and so is gated by the workspace
     * setting), and whether a repeat with the same arguments is harmless without a key.
     *
     * @var array<string, array{Effect, bool, bool}>
     */
    private const WRITES = [
        'create_draft_from_template' => [Effect::LocalWrite, false, false],
        'update_draft' => [Effect::LocalWrite, false, true],
        'send_envelope' => [Effect::ExternalWrite, true, true],
        'cancel_envelope' => [Effect::ExternalWrite, true, true],
        'resend_invitation' => [Effect::ExternalWrite, true, false],
        'set_contract_terms' => [Effect::LocalWrite, false, false],
        'record_contract_notice' => [Effect::LocalWrite, false, false],
        'request_upload_url' => [Effect::Upload, false, false],
        'import_agreement' => [Effect::LocalWrite, false, true],
    ];

    public function test_the_catalog_is_these_tools_in_this_order(): void
    {
        $catalog = app(McpToolCatalog::class);

        $this->assertSame(array_keys(self::TOOLS), array_keys($catalog->tools()));

        foreach (self::TOOLS as $name => [$operation, $scope]) {
            $tool = $catalog->tools()[$name];

            $this->assertSame($operation, $tool->operation->id, $name);
            $this->assertSame([$scope], $tool->operation->requirement->scopes, $name);
            $this->assertNotNull(Scope::tryFrom($scope), "{$name} requires a scope that does not exist.");
        }
    }

    public function test_the_registry_has_no_contract_violations(): void
    {
        $this->assertSame([], app(McpToolCatalog::class)->registry()->contractViolations());
    }

    public function test_every_read_is_a_read_and_says_so(): void
    {
        $catalog = app(McpToolCatalog::class);

        foreach ($catalog->tools() as $name => $tool) {
            if (array_key_exists($name, self::WRITES)) {
                continue;
            }

            $this->assertSame(Effect::Read, $tool->operation->effect, $name);
            $this->assertFalse($tool->sends(), $name);

            $annotations = $catalog->definition($tool)->annotations;

            $this->assertNotNull($annotations, $name);
            $this->assertTrue($annotations->readOnlyHint, $name);
            $this->assertFalse($annotations->openWorldHint, $name);
            $this->assertNull($annotations->destructiveHint, $name);
            $this->assertSame($tool->operation->title, $annotations->title, $name);
        }
    }

    public function test_every_write_says_what_it_does_and_takes_a_retry_key(): void
    {
        $catalog = app(McpToolCatalog::class);

        foreach (self::WRITES as $name => [$effect, $sends, $idempotent]) {
            $tool = $catalog->tools()[$name];
            $annotations = $catalog->definition($tool)->annotations;

            $this->assertSame($effect, $tool->operation->effect, $name);
            $this->assertSame($sends, $tool->sends(), $name);
            // send_envelope alone is also callable by a connection that may not send: it asks instead (issue #252).
            $tags = $name === 'send_envelope' ? [McpToolCatalog::SEND_TAG, McpToolCatalog::REQUEST_TAG] : [McpToolCatalog::SEND_TAG];
            $this->assertSame($sends ? $tags : [], $tool->operation->tags, $name);
            $this->assertSame($name === 'send_envelope', $tool->asks(), $name);
            $this->assertSame(IdempotencyKey::HeaderAndArgument, $tool->operation->safety->idempotencyKey, $name);

            $this->assertNotNull($annotations, $name);
            $this->assertFalse($annotations->readOnlyHint, $name);
            $this->assertSame($effect->destructive(), $annotations->destructiveHint, $name);
            $this->assertSame($effect->openWorld(), $annotations->openWorldHint, $name);
            $this->assertSame($idempotent, $annotations->idempotentHint, $name);
            $this->assertSame($tool->operation->title, $annotations->title, $name);

            // Only what reaches a person reaches outside the workspace.
            $this->assertSame($sends, $effect->openWorld(), $name);
        }
    }

    public function test_every_tool_is_one_documented_operation_on_a_route_requiring_its_scope(): void
    {
        $documented = OpenApiDocument::operations();
        $document = OpenApiDocument::toArray();

        foreach (app(McpToolCatalog::class)->tools() as $name => $tool) {
            $rest = $tool->rest();

            $this->assertContains($rest->method, array_key_exists($name, self::WRITES) ? ['POST', 'PATCH'] : ['GET'], $name);
            $this->assertContains($rest->method.' /api/v1'.$rest->path, $documented, "{$name} calls an undocumented route.");
            $this->assertSame(
                $tool->operation->id,
                $document['paths'][$rest->path][strtolower($rest->method)]['operationId'] ?? null,
                "{$name} is not the operation it names.",
            );

            $route = Route::getRoutes()->getByName((string) $rest->routeName);
            $this->assertInstanceOf(RoutingRoute::class, $route, "{$name} names no route.");
            $this->assertSame('api/v1'.$rest->path, $route->uri(), $name);
            $this->assertContains($rest->method, $route->methods(), $name);

            // A connection-scope tool is gated by the endpoint; every other tool's route
            // requires exactly the scope the tool is withheld without.
            $scope = $tool->operation->requirement->scopes[0];
            if ($scope !== McpToolCatalog::CONNECTION_SCOPE) {
                $this->assertContains('require-scope:'.$scope, $route->gatherMiddleware(), "{$name} and its route disagree about the scope.");
            }

            // A write's retry key reaches the route's replay protection.
            if ($tool->writes()) {
                $this->assertContains(ApiIdempotency::class, $route->gatherMiddleware(), "{$name}'s route ignores Idempotency-Key.");
            }

            foreach ($tool->embeds as $embed) {
                $this->assertContains('GET /api/v1'.$embed['path'], $documented, "{$name} embeds an undocumented route.");
            }
        }
    }

    public function test_every_input_is_closed_and_is_a_documented_parameter_of_the_route(): void
    {
        $catalog = app(McpToolCatalog::class);
        $document = OpenApiDocument::toArray();

        foreach ($catalog->tools() as $name => $tool) {
            $schema = $catalog->definition($tool)->inputSchema;
            $operation = $document['paths'][$tool->rest()->path][strtolower($tool->rest()->method)];

            $this->assertSame('object', $schema['type'], $name);
            $this->assertFalse($schema['additionalProperties'], "{$name} accepts arguments it does not declare.");

            $properties = array_keys(self::members($schema['properties'] ?? []));
            $parameters = array_column($operation['parameters'] ?? [], 'in', 'name');
            $body = self::requestBodyProperties($document, $operation);

            foreach ($properties as $property) {
                $this->assertNotEmpty(self::members($schema['properties'])[$property]['description'] ?? null, "{$name}.{$property} has no description.");

                if (in_array($property, $tool->rest()->pathParameters, true)) {
                    continue;
                }

                if (! $tool->writes()) {
                    $this->assertArrayHasKey($property, $parameters, "{$name} takes `{$property}`, which {$tool->operation->id} does not document.");

                    continue;
                }

                if ($property === McpTool::IDEMPOTENCY_ARGUMENT) {
                    $this->assertSame('header', $parameters[McpTool::IDEMPOTENCY_HEADER] ?? null, "{$tool->operation->id} documents no Idempotency-Key.");

                    continue;
                }

                // A write's other arguments are its JSON body, every one documented there.
                $this->assertContains($property, $body, "{$name} takes `{$property}`, which {$tool->operation->id}'s body does not document.");
            }

            // No document passes through MCP as bytes.
            $this->assertNotContains('document', $properties, "{$name} takes a document's bytes.");

            // Every path parameter is a required argument, held to a ULID.
            foreach ($tool->rest()->pathParameters as $parameter) {
                $this->assertContains($parameter, $schema['required'] ?? [], "{$name} does not require `{$parameter}`.");
                $this->assertSame('path', $parameters[$parameter], $name);
                $this->assertArrayHasKey('pattern', self::members($schema['properties'])[$parameter], $name);
            }

            if ($tool->writes()) {
                $this->assertContains(McpTool::IDEMPOTENCY_ARGUMENT, $properties, "{$name} takes no retry key.");
                $this->assertSame(
                    in_array($name, ['send_envelope', 'cancel_envelope'], true),
                    in_array(McpTool::IDEMPOTENCY_ARGUMENT, $schema['required'] ?? [], true),
                    "{$name}: only send_envelope and cancel_envelope require a retry key.",
                );
            }
        }
    }

    public function test_every_output_schema_is_the_rest_response_schema(): void
    {
        $catalog = app(McpToolCatalog::class);
        $schemas = app(SchemaCatalog::class);

        foreach ($catalog->tools() as $name => $tool) {
            $output = $catalog->definition($tool)->outputSchema;
            $this->assertIsArray($output, "{$name} declares no output schema.");

            if ($tool->embeds === [] && $tool->facts === []) {
                $this->assertEquals($schemas->forOperation($tool->operation->id), $output, "{$name} does not return {$tool->operation->id}'s response.");

                continue;
            }

            // A composite result is the REST resource's properties plus exactly its additions.
            $base = $schemas->forOperation($tool->operation->id);
            $added = [...array_column($tool->embeds, 'property'), ...array_keys($tool->facts)];

            $this->assertFalse($output['additionalProperties'], $name);
            $this->assertSame(
                [...array_keys(self::members($base['properties'])), ...$added],
                array_keys(self::members($output['properties'])),
                $name,
            );

            foreach (self::members($base['properties']) as $property => $schema) {
                $this->assertEquals($schema, self::members($output['properties'])[$property], "{$name}.{$property}");
            }
        }
    }

    public function test_tools_list_sends_exactly_the_catalog_definitions(): void
    {
        $credential = NativeApiScenario::create()->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::TemplatesRead, Scope::ContractsRead]);
        $catalog = app(McpToolCatalog::class);

        $listed = $this->mcp($credential, 'tools/list')->assertOk()->json('result.tools');

        // The read scopes list the reads; the write tools are listed by McpWriteToolsTest.
        $this->assertSame(array_keys(array_diff_key(self::TOOLS, self::WRITES)), array_column($listed, 'name'));

        foreach ($listed as $index => $definition) {
            $expected = json_decode(json_encode($catalog->definition($catalog->tools()[$definition['name']]), JSON_THROW_ON_ERROR), true);

            $this->assertEquals($expected, $definition, $definition['name']);
        }
    }

    public function test_the_version_is_a_fingerprint_of_the_definitions(): void
    {
        $catalog = app(McpToolCatalog::class);

        $this->assertSame($catalog->version(), (new McpToolCatalog(app(SchemaCatalog::class)))->version());
        $this->assertMatchesRegularExpression('/^'.preg_quote(McpToolCatalog::VERSION_BASE, '/').'\+[0-9a-f]{12}$/', $catalog->version());
    }

    public function test_a_read_must_be_a_get(): void
    {
        $operation = app(McpToolCatalog::class)->find('whoami')->operation;

        $this->expectException(\LogicException::class);

        new McpTool($operation->with(rest: new RestBinding('POST', '/me')));
    }

    public function test_a_write_cannot_be_a_get(): void
    {
        $operation = app(McpToolCatalog::class)->find('send_envelope')->operation;

        $this->expectException(\LogicException::class);

        new McpTool($operation->with(rest: new RestBinding('GET', '/envelopes/{envelope}', pathParameters: ['envelope'])));
    }

    public function test_a_write_must_take_a_retry_key(): void
    {
        $operation = app(McpToolCatalog::class)->find('create_draft_from_template')->operation;

        $this->expectException(\LogicException::class);

        new McpTool($operation->with(safety: new WriteSafety));
    }

    public function test_a_write_embeds_nothing(): void
    {
        $operation = app(McpToolCatalog::class)->find('update_draft')->operation;

        $this->expectException(\LogicException::class);

        new McpTool($operation, embeds: [[
            'property' => 'values',
            'operation' => 'listEnvelopeValues',
            'path' => '/envelopes/{envelope}/values',
            'description' => 'Values.',
        ]]);
    }

    /**
     * The property names of an operation's JSON request body, following its `$ref`.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $operation
     * @return list<string>
     */
    private static function requestBodyProperties(array $document, array $operation): array
    {
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? [];
        $ref = $schema['$ref'] ?? null;

        if (is_string($ref)) {
            $schema = $document['components']['schemas'][substr($ref, strlen('#/components/schemas/'))] ?? [];
        }

        return array_keys((array) ($schema['properties'] ?? []));
    }

    /**
     * @return array<string, mixed>
     */
    private static function members(mixed $value): array
    {
        if ($value instanceof stdClass) {
            return array_map(
                static fn (mixed $member): mixed => $member instanceof stdClass ? get_object_vars($member) : $member,
                get_object_vars($value),
            );
        }

        return (array) $value;
    }
}

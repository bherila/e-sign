<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Signing\Envelopes\EnvelopeState;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\DeploymentFlags;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\OperationToolFactory;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use Bherila\McpLaravelBridge\Capabilities\SchemaRef;
use Bherila\McpLaravelBridge\OpenApi\SchemaCatalog;
use Bherila\McpLaravelBridge\Schema\SchemaTraversal;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use stdClass;

/**
 * Every MCP tool, declared once (docs/api/mcp-v1.md).
 *
 * Each tool is an operation of the native API: the bridge's capability registry holds the
 * declaration, and everything else is derived from it. The tool's name, wording, annotations
 * and input schema come from here; its output schema is the REST response's, read from the
 * committed OpenAPI document (resources/api/openapi-v1.json); which credential sees it is the
 * bridge's availability check over the same scope the REST route requires; and what it does is
 * one in-process `GET` on that route ({@see RestToolCaller}). A tool therefore cannot see,
 * do, or reveal anything the REST call it mirrors cannot, and its tenancy is the route's:
 * the credential decides the workspace and there is no workspace argument anywhere.
 *
 * All of them are reads. Write tools arrive with #241.
 */
final class McpToolCatalog
{
    /** The scope the endpoint itself requires, before any tool's own. */
    public const CONNECTION_SCOPE = 'mcp:use';

    /** The base of `serverInfo.version`; the catalog's fingerprint is appended to it. */
    public const VERSION_BASE = '1.0.0';

    /**
     * Laravel's `whereUlid` constraint, so an id the route would refuse is refused before the
     * call, and nothing but an id can ever reach the path.
     */
    private const ULID_PATTERN = '^[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}$';

    /** @var array<string, McpTool>|null */
    private ?array $tools = null;

    /** @var array<string, Tool> */
    private array $definitions = [];

    public function __construct(private readonly SchemaCatalog $schemas) {}

    /**
     * Every tool, keyed by its MCP name, in the order they are listed.
     *
     * @return array<string, McpTool>
     */
    public function tools(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }

        $tools = [];

        foreach ($this->declare() as $tool) {
            $tools[$tool->name()] = $tool;
        }

        return $this->tools = $tools;
    }

    public function find(string $name): ?McpTool
    {
        return $this->tools()[$name] ?? null;
    }

    public function registry(): OperationRegistry
    {
        return (new OperationRegistry)->register(...array_values(array_map(
            static fn (McpTool $tool): Operation => $tool->operation,
            $this->tools(),
        )));
    }

    /**
     * Who may use which tool. No deployment flag withdraws a read: the kill switch is the whole
     * endpoint (`esign.mcp.enabled`), not a tool at a time.
     */
    public function availability(): Availability
    {
        return new Availability($this->registry(), new class implements DeploymentFlags
        {
            public function enabled(string $flag): bool
            {
                return false;
            }
        });
    }

    /** The definition `tools/list` sends for a tool. */
    public function definition(McpTool $tool): Tool
    {
        return $this->definitions[$tool->name()] ??= $this->define($tool);
    }

    private function define(McpTool $tool): Tool
    {
        $factory = new OperationToolFactory($this->schemas, connectionScopes: [self::CONNECTION_SCOPE]);
        $operation = $tool->operation;

        return new Tool(
            name: $tool->name(),
            title: $operation->title,
            inputSchema: $factory->inputSchema($operation),
            description: $operation->description,
            annotations: new ToolAnnotations(
                title: $operation->title,
                readOnlyHint: $operation->effect->readOnly(),
                destructiveHint: $operation->effect->readOnly() ? null : $operation->effect->destructive(),
                idempotentHint: $operation->effect->readOnly() ? null : $operation->isIdempotent(),
                openWorldHint: $operation->effect->openWorld(),
            ),
            outputSchema: $factory->outputSchema($operation),
        );
    }

    /**
     * `serverInfo.version`: the base and a fingerprint of every tool definition, so a client
     * that caches a tool list per server version sees a new version whenever a release changes
     * any tool, and the same one when none changed.
     */
    public function version(): string
    {
        $catalog = [];

        foreach ($this->tools() as $name => $tool) {
            $catalog[$name] = self::canonical(json_decode(
                json_encode($this->definition($tool), JSON_THROW_ON_ERROR),
                flags: JSON_THROW_ON_ERROR,
            ));
        }

        ksort($catalog, SORT_STRING);

        $fingerprint = hash('sha256', json_encode($catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::VERSION_BASE.'+'.substr($fingerprint, 0, 12);
    }

    /**
     * @return list<McpTool>
     */
    private function declare(): array
    {
        return [
            new McpTool(
                new Operation(
                    id: 'getPrincipal',
                    title: 'Who am I',
                    description: 'Describe the credential this connection uses: the one workspace it belongs to (every '
                        .'other tool sees that workspace and no other), its label and expiry, the scopes it holds, and '
                        .'`agents_may_send`, whether this connection may send envelopes for signature. It is always false: '
                        .'every tool here only reads. Call it first to learn which workspace you are in and which tools '
                        .'your scopes allow.',
                    effect: Effect::Read,
                    requirement: new Requirement(scopes: [self::CONNECTION_SCOPE]),
                    rest: new RestBinding('GET', '/me', routeName: 'api.v1.me'),
                    mcp: new McpBinding(name: 'whoami'),
                    input: self::input([]),
                    output: $this->withProperties(
                        $this->schemas->schema('Principal'),
                        [
                            'agents_may_send' => [
                                'type' => 'boolean',
                                'description' => 'Whether this connection may send envelopes for signature. Always false: '
                                    .'these tools only read, and a person sends from the workspace.',
                            ],
                        ],
                    ),
                ),
                constants: [
                    'agents_may_send' => ['value' => false, 'schema' => ['type' => 'boolean']],
                ],
            ),

            new McpTool(new Operation(
                id: 'listEnvelopes',
                title: 'List envelopes',
                description: 'List the workspace\'s envelopes (agreements sent, or being prepared, for signature), newest '
                    .'first, as summaries. Every filter is optional and they combine with AND. Results come a page at a '
                    .'time: when `meta.next_cursor` is a string there are more, so call again with it as `cursor` and the '
                    .'same filters; null means this was the last page. Use get_envelope for one envelope in full.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::EnvelopesRead->value]),
                rest: new RestBinding('GET', '/envelopes', routeName: 'api.v1.envelopes.index'),
                mcp: new McpBinding(name: 'list_envelopes'),
                input: self::input([
                    'state' => [
                        'type' => 'array',
                        'items' => ['type' => 'string', 'enum' => array_map(
                            static fn (EnvelopeState $state): string => $state->value,
                            EnvelopeState::cases(),
                        )],
                        'minItems' => 1,
                        'maxItems' => count(EnvelopeState::cases()),
                        'uniqueItems' => true,
                        'description' => 'Only envelopes in one of these states. `draft` is being prepared and has not '
                            .'been sent; `sent` and `in_progress` are out for signature (in_progress once someone has '
                            .'acted); `finalizing` is signed and being sealed; `completed` is fully signed and sealed; '
                            .'`cancelled`, `declined`, `expired` and `finalization_failed` ended without completing.',
                    ],
                    'q' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 100,
                        'description' => 'Text to find in the title or in a recipient\'s name or email address, as a '
                            .'case-insensitive substring.',
                    ],
                    'created_from' => self::instant('Only envelopes created at or after this time.'),
                    'created_before' => self::instant('Only envelopes created before this time.'),
                    'completed_from' => self::instant('Only envelopes that completed at or after this time. Leaves out every envelope that has not completed.'),
                    'completed_before' => self::instant('Only envelopes that completed before this time. Leaves out every envelope that has not completed.'),
                    'recipient_email' => [
                        'type' => 'string',
                        'minLength' => 3,
                        'maxLength' => 255,
                        'description' => 'Only envelopes with a recipient at exactly this email address (case-insensitive). '
                            .'Use `q` for part of an address.',
                    ],
                    ...self::page(),
                ]),
                output: SchemaRef::responseOf('listEnvelopes'),
            )),

            new McpTool(
                new Operation(
                    id: 'getEnvelope',
                    title: 'Get an envelope',
                    description: 'One envelope in full: its state and dates, its documents, each recipient in signing '
                        .'order with their own state and when they were invited, reminded, signed or declined, and the '
                        .'delivery of their latest invitation or reminder (`delivery`: whether it was delivered, bounced '
                        .'or reported as spam, and whether a person needs to act on it), the contract it belongs to '
                        .'(`contract`), and `values`: every field with what has been filled in so far. Signature images '
                        .'are not included.',
                    effect: Effect::Read,
                    requirement: new Requirement(scopes: [Scope::EnvelopesRead->value]),
                    rest: new RestBinding('GET', '/envelopes/{envelope}', routeName: 'api.v1.envelopes.show', pathParameters: ['envelope']),
                    mcp: new McpBinding(name: 'get_envelope'),
                    input: self::input(['envelope' => self::id('envelope')], ['envelope']),
                    output: $this->withProperties(
                        $this->schemas->schema('Envelope'),
                        ['values' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/$defs/FieldValue'],
                            'description' => 'Every field of the envelope with its current value (`GET /envelopes/{envelope}/values`).',
                        ]],
                        ['FieldValue' => $this->schemas->schema('FieldValue')],
                    ),
                ),
                embeds: [[
                    'property' => 'values',
                    'operation' => 'listEnvelopeValues',
                    'path' => '/envelopes/{envelope}/values',
                    'description' => 'Every field of the envelope with its current value.',
                ]],
            ),

            new McpTool(new Operation(
                id: 'listEnvelopeEvents',
                title: 'Get an envelope\'s events',
                description: 'The timeline of one envelope, oldest first: sent, viewed, signed, declined, reminded, '
                    .'completed and the rest, each with when it happened and what it concerned. Paged like list_envelopes: '
                    .'pass `meta.next_cursor` back as `cursor` while it is a string.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::EnvelopesRead->value]),
                rest: new RestBinding('GET', '/envelopes/{envelope}/events', routeName: 'api.v1.envelopes.events', pathParameters: ['envelope']),
                mcp: new McpBinding(name: 'get_envelope_events'),
                input: self::input(['envelope' => self::id('envelope'), ...self::page()], ['envelope']),
                output: SchemaRef::responseOf('listEnvelopeEvents'),
            )),

            new McpTool(new Operation(
                id: 'getEnvelopeDownloadLinks',
                title: 'Get download links for a completed envelope',
                description: 'Short-lived links (valid for 15 minutes, until `expires_at`) to a completed envelope\'s '
                    .'files: the executed PDF, sealed by the service, the completion report, the machine-readable '
                    .'evidence, and the whole evidence bundle as a zip. Anyone holding a link can download that one '
                    .'file until it expires, so give it only to the person who asked. An envelope that has not '
                    .'completed is `not_completed`; ask again after it completes.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::EnvelopesRead->value]),
                rest: new RestBinding('GET', '/envelopes/{envelope}/download-links', routeName: 'api.v1.envelopes.download-links', pathParameters: ['envelope']),
                mcp: new McpBinding(name: 'get_envelope_download_links'),
                input: self::input(['envelope' => self::id('envelope')], ['envelope']),
                output: SchemaRef::responseOf('getEnvelopeDownloadLinks'),
            )),

            new McpTool(new Operation(
                id: 'listTemplates',
                title: 'List templates',
                description: 'List the workspace\'s templates (reusable agreements with their signing fields placed), '
                    .'each with its current published version. Paged like list_envelopes. Use get_template for every '
                    .'published version, its recipient roles, and which fields become contract terms.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::TemplatesRead->value]),
                rest: new RestBinding('GET', '/templates', routeName: 'api.v1.templates.index'),
                mcp: new McpBinding(name: 'list_templates'),
                input: self::input(self::page()),
                output: SchemaRef::responseOf('listTemplates'),
            )),

            new McpTool(new Operation(
                id: 'getTemplate',
                title: 'Get a template',
                description: 'One template with every published version, oldest first. Each version lists the '
                    .'recipient roles to address (`recipients`), the document it copies, and `term_roles`: which '
                    .'field\'s value becomes which contract term when an envelope sent from it completes.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::TemplatesRead->value]),
                rest: new RestBinding('GET', '/templates/{template}', routeName: 'api.v1.templates.show', pathParameters: ['template']),
                mcp: new McpBinding(name: 'get_template'),
                input: self::input(['template' => self::id('template')], ['template']),
                output: SchemaRef::responseOf('getTemplate'),
            )),

            new McpTool(new Operation(
                id: 'listContracts',
                title: 'List contracts',
                description: 'List the workspace\'s contracts, newest first. A contract is the agreement as it stands '
                    .'over time: the envelope that created it or an imported document, and every amendment, renewal '
                    .'and notice since. Each has its status, counterparties, effective date, current term end, notice '
                    .'deadline and end date. Every filter is optional. Paged like list_envelopes. Use get_contract for '
                    .'its instruments and terms.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::ContractsRead->value]),
                rest: new RestBinding('GET', '/contracts', routeName: 'api.v1.contracts.index'),
                mcp: new McpBinding(name: 'list_contracts'),
                input: self::input([
                    'status' => [
                        'type' => 'array',
                        'items' => ['type' => 'string', 'enum' => array_map(
                            static fn (ContractStatus $status): string => $status->value,
                            ContractStatus::cases(),
                        )],
                        'minItems' => 1,
                        'maxItems' => count(ContractStatus::cases()),
                        'uniqueItems' => true,
                        'description' => 'Only contracts with one of these statuses. `pending` has not taken effect yet; '
                            .'`active` is in force; `expiring` is in force and ends or reaches its notice deadline soon; '
                            .'`expired` reached its end; `terminated` was ended by notice. `superseded` is reserved and '
                            .'matches nothing yet.',
                    ],
                    'reference' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 191,
                        'description' => 'The workspace\'s own reference for the contract, matched exactly.',
                    ],
                    'counterparty' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 100,
                        'description' => 'Text to find in a counterparty\'s name or email address, as a case-insensitive substring.',
                    ],
                    'expiring_before' => [
                        'type' => 'string',
                        'format' => 'date',
                        'pattern' => '^\d{4}-\d{2}-\d{2}$',
                        'description' => 'A date, YYYY-MM-DD, inclusive: contracts that have not ended and either end on '
                            .'or before it, or have a notice deadline between today and it. Use it to find renewals and '
                            .'notice deadlines coming up.',
                    ],
                    ...self::page(),
                ]),
                output: SchemaRef::responseOf('listContracts'),
            )),

            new McpTool(new Operation(
                id: 'getContract',
                title: 'Get a contract',
                description: 'One contract in full: its status and upcoming dates (effective date, current term end, '
                    .'notice deadline, end), its instruments in order (the original agreement, amendments, renewals, '
                    .'notices), its effective terms with the instrument and field each came from (`terms`), and every '
                    .'term ever recorded (`term_history`).',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::ContractsRead->value]),
                rest: new RestBinding('GET', '/contracts/{contract}', routeName: 'api.v1.contracts.show', pathParameters: ['contract']),
                mcp: new McpBinding(name: 'get_contract'),
                input: self::input(['contract' => self::id('contract')], ['contract']),
                output: SchemaRef::responseOf('getContract'),
            )),

            new McpTool(new Operation(
                id: 'getContractHistory',
                title: 'Get a contract\'s history',
                description: 'Every change to one contract, oldest first: instruments added or moved, terms recorded, '
                    .'notices given, status changes, each with when it happened and who did it. Paged like list_envelopes.',
                effect: Effect::Read,
                requirement: new Requirement(scopes: [Scope::ContractsRead->value]),
                rest: new RestBinding('GET', '/contracts/{contract}/history', routeName: 'api.v1.contracts.history', pathParameters: ['contract']),
                mcp: new McpBinding(name: 'get_contract_history'),
                input: self::input(['contract' => self::id('contract'), ...self::page()], ['contract']),
                output: SchemaRef::responseOf('getContractHistory'),
            )),
        ];
    }

    /**
     * A closed input schema. A tool with no arguments still declares an object, so a client
     * sends `{}`.
     *
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function input(array $properties, array $required = []): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new stdClass : $properties,
            'additionalProperties' => false,
        ];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function id(string $what): array
    {
        return [
            'type' => 'string',
            'pattern' => self::ULID_PATTERN,
            'description' => "The {$what}'s id, a 26-character ULID exactly as a list or another tool returned it. "
                .'An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the '
                .'same answer on purpose.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function instant(string $meaning): array
    {
        return [
            'type' => 'string',
            'maxLength' => 40,
            'description' => $meaning.' A date (YYYY-MM-DD, meaning midnight UTC) or an RFC 3339 date-time with '
                .'its offset, such as 2026-12-01T09:30:00Z. Ranges are half-open: `_from` is inclusive and '
                .'`_before` is exclusive.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function page(): array
    {
        return [
            'cursor' => [
                'type' => 'string',
                'minLength' => 1,
                'maxLength' => 255,
                'description' => 'Omit for the first page. To get the next one, pass `meta.next_cursor` from the previous '
                    .'result unchanged, with the same filters. A value this API did not issue is `invalid_cursor`.',
            ],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => 100,
                'description' => 'How many to return in this page, 1 to 100. Defaults to 25.',
            ],
        ];
    }

    /**
     * A REST resource's schema with properties a tool adds to it, closed: the tool's result is
     * that resource and exactly these additions.
     *
     * @param  array<string, mixed>  $base  A packaged component ({@see SchemaCatalog::schema()}).
     * @param  array<string, array<string, mixed>>  $properties
     * @param  array<string, array<string, mixed>>  $components  Packaged components the added properties reference as `#/$defs/<name>`.
     * @return array<string, mixed>
     */
    private function withProperties(array $base, array $properties, array $components = []): array
    {
        $defs = (array) ($base['$defs'] ?? []);

        foreach ($components as $name => $component) {
            $defs = [...$defs, ...(array) ($component['$defs'] ?? [])];
            unset($component['$defs']);
            $defs[$name] = $component;
        }

        $schema = $base;
        $schema['properties'] = [...(array) ($base['properties'] ?? []), ...$properties];
        $schema['required'] = array_values(array_unique([...($base['required'] ?? []), ...array_keys($properties)]));
        $schema['additionalProperties'] = false;

        if ($defs !== []) {
            ksort($defs);
            $schema['$defs'] = $defs;
        }

        return (array) SchemaTraversal::normalize($schema);
    }

    /**
     * Object keys sorted at every depth, so reordering keys in source changes no fingerprint.
     */
    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::canonical(...), $value);
        }

        if ($value instanceof stdClass) {
            $members = get_object_vars($value);
            ksort($members, SORT_STRING);

            return (object) array_map(self::canonical(...), $members);
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Signing\Envelopes\EnvelopeState;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\DeploymentFlags;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\IdempotencyKey;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\OperationToolFactory;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use Bherila\McpLaravelBridge\Capabilities\SchemaRef;
use Bherila\McpLaravelBridge\Capabilities\WriteSafety;
use Bherila\McpLaravelBridge\OpenApi\SchemaCatalog;
use Bherila\McpLaravelBridge\Schema\SchemaTraversal;
use Mcp\Schema\Tool;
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
 * Reads are `GET`s. Writes prepare drafts and record contract changes; the three that reach a
 * person by email (send, cancel, resend) carry {@see SEND_TAG} and are offered only while the
 * connection may send ({@see AgentSendPolicy}); their REST routes refuse a person's agent the same
 * way ({@see self::sendOperations()}). Send alone also carries {@see REQUEST_TAG}: a connection that
 * may not send still calls it, and it asks a person to approve the send instead (issue #252). Every write takes an `idempotency_key`,
 * passed to the route as its `Idempotency-Key` header. No tool carries document bytes: an
 * agreement or a notice letter is PUT to a signed URL from request_upload_url and named by its
 * `document_id`.
 *
 * `idempotentHint` is true only where repeating a call with the same arguments does nothing more
 * even if the client left the optional key out: send_envelope and cancel_envelope require the
 * key, update_draft sets the same state again, and import_agreement is idempotent on its source
 * id. Every other write says false, because without a key a repeat does it again.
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

    /** The tag of a tool that reaches a person, offered only while the connection may send. */
    public const SEND_TAG = 'send';

    /**
     * The tag of the one send tool a connection that may not send can still call: it asks to
     * send instead, and a person approves or declines (issue #252, App\Domain\Integration\
     * SendRequests\SendRequests). Cancel and resend stay all-or-nothing.
     */
    public const REQUEST_TAG = 'send_request';

    /** The send operation: offered to every connection holding its scope, sending or asking. */
    public const SEND_OPERATION = 'sendEnvelope';

    private const IDEMPOTENCY = McpTool::IDEMPOTENCY_ARGUMENT;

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

    /**
     * The operations that reach a person (tagged {@see SEND_TAG}): the REST routes
     * App\Http\Middleware\Api\EnsureAgentMaySend refuses to a person's agent that may not send.
     *
     * @return list<Operation>
     */
    public function sendOperations(): array
    {
        return array_values(array_filter(
            array_map(static fn (McpTool $tool): Operation => $tool->operation, $this->tools()),
            static fn (Operation $operation): bool => in_array(self::SEND_TAG, $operation->tags, true),
        ));
    }

    public function registry(): OperationRegistry
    {
        return (new OperationRegistry)->register(...array_values(array_map(
            static fn (McpTool $tool): Operation => $tool->operation,
            $this->tools(),
        )));
    }

    /**
     * Who may use which tool: the scope the REST route requires, then, for a send tool, whether
     * the connection may send ({@see AgentSendPolicy}). No deployment
     * flag withdraws a tool: the kill switch is the whole endpoint (`esign.mcp.enabled`), not a
     * tool at a time.
     */
    public function availability(): Availability
    {
        return new Availability($this->registry(), new class implements DeploymentFlags
        {
            public function enabled(string $flag): bool
            {
                return false;
            }
        }, new AgentSendPolicy);
    }

    /** The definition `tools/list` sends for a tool. */
    public function definition(McpTool $tool): Tool
    {
        return $this->definitions[$tool->name()] ??= $this->define($tool);
    }

    /**
     * The bridge's tool, which carries `securitySchemes` (and its `_meta` mirror): the OAuth
     * scopes a client needs for this tool, `mcp:use` included, so a client connecting with
     * OAuth (issue #242) can ask for exactly what the tools it will call require.
     */
    private function define(McpTool $tool): Tool
    {
        return (new OperationToolFactory($this->schemas, connectionScopes: [self::CONNECTION_SCOPE]))
            ->tool($tool->operation);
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
                        .'other tool sees that workspace and no other), its label and expiry, the scopes it holds, '
                        .'`agents_may_send`, whether this connection may send envelopes, cancel them and resend '
                        .'invitations, and `agents_may_request_send`, whether send_envelope instead asks a person to '
                        .'approve the send. `limits` says how many tool calls this connection may make and how many are '
                        .'left. Call it first to learn which workspace you are in and which tools your scopes allow.',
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
                                'description' => 'Whether this connection may send envelopes, cancel them and resend '
                                    .'invitations: true when it may send (for a person\'s connection, their agent '
                                    .'permissions in the workspace allow it; for a service credential, an owner or '
                                    .'administrator allowed it) and it holds `envelopes:write`. Otherwise false: a '
                                    .'person sends the drafts an agent prepares, or approves the send it asks for '
                                    .'(`agents_may_request_send`).',
                            ],
                            'agents_may_request_send' => [
                                'type' => 'boolean',
                                'description' => 'Whether send_envelope asks rather than sends: true when this connection '
                                    .'holds `envelopes:write` but may not send. Calling send_envelope then records a send '
                                    .'request on the draft and answers `approval: pending`; a person approves it (and the '
                                    .'envelope is sent as them) or declines it in the app. Follow it with get_envelope\'s '
                                    .'`send_request`. Cancelling and resending stay unavailable.',
                            ],
                            'limits' => self::limitsSchema(),
                        ],
                    ),
                ),
                facts: [
                    'agents_may_send' => 'Whether this connection sends, cancels and resends: it may send and it holds `envelopes:write`.',
                    'agents_may_request_send' => 'Whether send_envelope asks a person to approve the send: it holds `envelopes:write` and may not send.',
                    'limits' => 'How many tool calls this connection may make, and how many are left.',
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
                            .'`expired` reached its end; `terminated` was ended by notice; `no_documents` holds no document, '
                            .'every one having been moved to another contract. `superseded` is reserved and matches nothing yet.',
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

            new McpTool(new Operation(
                id: 'createEnvelope',
                title: 'Create a draft from a template',
                description: 'Prepare a draft envelope from a published template version: who signs in each role, the '
                    .'values the sender fills in, and a title. Nothing is sent and nobody is emailed. The result is the '
                    .'draft, with `console_url`, where a person in the workspace reviews it and sends it. Get the version '
                    .'id, its roles (`recipients[].id`) and the fields you may fill (`sender_fields`) from get_template. '
                    .'To send the agreement against an existing contract (an amendment, renewal, termination or notice '
                    .'of it) rather than start a new contract when it completes, give `contract`, which needs '
                    .'`contracts:write` too.',
                effect: Effect::LocalWrite,
                requirement: new Requirement(scopes: [Scope::EnvelopesWrite->value]),
                idempotent: false,
                safety: self::retryable('A retry without the key creates a second draft.'),
                rest: new RestBinding('POST', '/envelopes', routeName: 'api.v1.envelopes.store', successStatuses: [201]),
                mcp: new McpBinding(name: 'create_draft_from_template'),
                input: self::input([
                    'template_version_id' => [
                        'type' => 'string',
                        'pattern' => self::ULID_PATTERN,
                        'description' => 'A published template version\'s id, from get_template (`versions[].id`) or '
                            .'list_templates. The draft copies that version\'s document, fields and roles.',
                    ],
                    'title' => self::title('Defaults to the template\'s name.'),
                    'recipients' => $this->recipients(),
                    'values' => self::values(),
                    'contract' => $this->contractLink(),
                    'expires_in_hours' => [
                        'type' => ['integer', 'null'],
                        'minimum' => 1,
                        'maximum' => 87600,
                        'description' => 'How long the envelope stays open for signing once sent, in hours. Omit for '
                            .'seven days; null for an envelope that never expires.',
                    ],
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['template_version_id']),
                output: SchemaRef::responseOf('createEnvelope'),
            )),

            new McpTool(new Operation(
                id: 'updateEnvelope',
                title: 'Update a draft',
                description: 'Change a draft envelope before it is sent: its title, who signs in each role (name and '
                    .'email), the values the sender fills in, and the contract it is sent against. Only what you pass '
                    .'changes. An envelope that has been sent cannot be changed (`illegal_transition`); cancel it and '
                    .'prepare a new draft instead.',
                effect: Effect::LocalWrite,
                requirement: new Requirement(scopes: [Scope::EnvelopesWrite->value]),
                idempotent: true,
                safety: self::retryable('Updating to the same input again leaves the draft as it is.'),
                rest: new RestBinding('PATCH', '/envelopes/{envelope}', routeName: 'api.v1.envelopes.update', pathParameters: ['envelope']),
                mcp: new McpBinding(name: 'update_draft'),
                input: self::input([
                    'envelope' => self::id('envelope'),
                    'title' => self::title('The new title.'),
                    'recipients' => $this->recipients(),
                    'values' => self::values(),
                    'contract' => [
                        'oneOf' => [$this->contractLink(), ['type' => 'null']],
                        'description' => 'An object sets or replaces the contract the draft is sent against; null clears '
                            .'it; leave it out to keep it. Needs `contracts:write`.',
                    ],
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['envelope']),
                output: SchemaRef::responseOf('updateEnvelope'),
            )),

            new McpTool(new Operation(
                id: self::SEND_OPERATION,
                title: 'Send an envelope',
                description: 'Send a draft for signature: the first recipients in signing order are emailed an '
                    .'invitation at once, and the rest as their turn comes. This reaches people and cannot be taken '
                    .'back, only cancelled; send only what the person asked you to send. Every problem that stops it '
                    .'(a missing email, a required value not filled) comes back at once under `details.problems`. The '
                    .'result is the sent envelope: who it went to, in which order, and each recipient\'s state. '
                    .'When this connection may not send (whoami\'s `agents_may_request_send`), nothing is sent: the '
                    .'call asks a person to approve the send, and the result is the draft with `approval: pending`, '
                    .'its `send_request` and its `console_url`. A person approves it in the app (the envelope is then '
                    .'sent as them, exactly as the draft stood when you asked) or declines it, with a reason you can '
                    .'read; any edit to the draft first cancels the request. Follow `send_request.state` with '
                    .'get_envelope: `pending`, `approved`, `declined`, `expired` or `invalidated`. Asking again while '
                    .'a request is pending returns that request. Requires `idempotency_key`: retrying with the same '
                    .'key returns the first result and never sends or asks twice.',
                effect: Effect::ExternalWrite,
                requirement: new Requirement(scopes: [Scope::EnvelopesWrite->value]),
                safety: self::retryable('Required: an envelope is sent once whatever the retries.'),
                rest: new RestBinding('POST', '/envelopes/{envelope}/send', routeName: 'api.v1.envelopes.send', pathParameters: ['envelope']),
                mcp: new McpBinding(name: 'send_envelope'),
                input: self::input([
                    'envelope' => self::id('envelope'),
                    self::IDEMPOTENCY => self::idempotencyKey(true),
                ], ['envelope', self::IDEMPOTENCY]),
                output: SchemaRef::responseOf('sendEnvelope'),
                tags: [self::SEND_TAG, self::REQUEST_TAG],
            )),

            new McpTool(new Operation(
                id: 'cancelEnvelope',
                title: 'Cancel an envelope',
                description: 'Withdraw an envelope that is a draft or out for signature. Recipients who were invited are '
                    .'told it was cancelled, with the reason, and their signing links stop working. A completed '
                    .'envelope cannot be cancelled (`illegal_transition`). Requires a reason and `idempotency_key`.',
                effect: Effect::ExternalWrite,
                requirement: new Requirement(scopes: [Scope::EnvelopesWrite->value]),
                safety: self::retryable('Required: recipients are told once whatever the retries.'),
                rest: new RestBinding('POST', '/envelopes/{envelope}/cancel', routeName: 'api.v1.envelopes.cancel', pathParameters: ['envelope']),
                mcp: new McpBinding(name: 'cancel_envelope'),
                input: self::input([
                    'envelope' => self::id('envelope'),
                    'reason' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 500,
                        'description' => 'Why it is cancelled. Recipients who were invited read it, and it is kept on the '
                            .'envelope and in its history. At most 500 characters.',
                    ],
                    self::IDEMPOTENCY => self::idempotencyKey(true),
                ], ['envelope', 'reason', self::IDEMPOTENCY]),
                output: SchemaRef::responseOf('cancelEnvelope'),
                tags: [self::SEND_TAG],
            )),

            new McpTool(new Operation(
                id: 'resendEnvelopeInvitation',
                title: 'Resend an invitation',
                description: 'Email one recipient a fresh signing link, for an envelope out for signature whose turn it '
                    .'is: a link that was lost or went to spam. The link sent before stops working. Refused within a '
                    .'few minutes of the last invitation or reminder to them (`too_many_requests`, with '
                    .'`details.retry_after_seconds`), and for a recipient who is not being waited on (`conflict`). Take '
                    .'the recipient id from get_envelope (`recipients[].id`).',
                effect: Effect::ExternalWrite,
                requirement: new Requirement(scopes: [Scope::EnvelopesWrite->value]),
                idempotent: false,
                safety: self::retryable('A retry with the key returns the first result; without it, the cooldown refuses a second email.'),
                rest: new RestBinding(
                    'POST',
                    '/envelopes/{envelope}/recipients/{recipient}/resend',
                    routeName: 'api.v1.envelopes.recipients.resend',
                    pathParameters: ['envelope', 'recipient'],
                ),
                mcp: new McpBinding(name: 'resend_invitation'),
                input: self::input([
                    'envelope' => self::id('envelope'),
                    'recipient' => self::id('recipient'),
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['envelope', 'recipient']),
                output: SchemaRef::responseOf('resendEnvelopeInvitation'),
                tags: [self::SEND_TAG],
            )),

            new McpTool(new Operation(
                id: 'setContractTerms',
                title: 'Set a contract\'s terms',
                description: 'Record terms on one instrument of a contract (its original, an amendment, a renewal): the '
                    .'effective date, term end, auto-renewal, renewal term, notice period, or termination date. A term '
                    .'left out is left alone; null is a value. Earlier instruments\' terms stay in the history, and the '
                    .'contract\'s status and dates are worked out again. A note saying why is required. Take the '
                    .'instrument id from get_contract (`instruments[].id`).',
                effect: Effect::LocalWrite,
                requirement: new Requirement(scopes: [Scope::ContractsWrite->value]),
                idempotent: false,
                safety: self::retryable('Setting the same terms again records them again in the history.'),
                rest: new RestBinding(
                    'POST',
                    '/contracts/{contract}/instruments/{instrument}/terms',
                    routeName: 'api.v1.contracts.terms.store',
                    pathParameters: ['contract', 'instrument'],
                ),
                mcp: new McpBinding(name: 'set_contract_terms'),
                input: self::input([
                    'contract' => self::id('contract'),
                    'instrument' => self::id('instrument'),
                    'terms' => $this->requestProperty('SetContractTerms', 'terms'),
                    'note' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 1000,
                        'description' => 'Why, for example where in the document the term is found. Kept with every '
                            .'entry and in the audit trail.',
                    ],
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['contract', 'instrument', 'terms', 'note']),
                output: SchemaRef::responseOf('setContractTerms'),
            )),

            new McpTool(new Operation(
                id: 'recordContractNotice',
                title: 'Record a contract notice',
                description: 'Record a notice that was given outside this service: a termination, a notice of '
                    .'non-renewal, or another notice. It is added to the contract\'s history as "Recorded, not signed" '
                    .'on the day it was given; a termination ends the contract on its effective date, and a non-renewal '
                    .'notice stops it renewing. To keep the letter with it, upload it first with request_upload_url and '
                    .'pass its `document_id`.',
                effect: Effect::LocalWrite,
                requirement: new Requirement(scopes: [Scope::ContractsWrite->value]),
                idempotent: false,
                safety: self::retryable('A retry without the key records a second notice.'),
                rest: new RestBinding('POST', '/contracts/{contract}/notices', routeName: 'api.v1.contracts.notices.store', pathParameters: ['contract'], successStatuses: [201]),
                mcp: new McpBinding(name: 'record_contract_notice'),
                input: self::input([
                    'contract' => self::id('contract'),
                    'kind' => [
                        ...$this->requestProperty('RecordContractNotice', 'kind'),
                        'description' => '`termination` ends the contract on `effective_date`; `non_renewal_notice` stops '
                            .'it renewing at the end of the term that date falls in; `notice` is any other notice, kept in '
                            .'the history and changing no term.',
                    ],
                    'effective_date' => self::date($this->requestProperty('RecordContractNotice', 'effective_date')),
                    'given_date' => self::date($this->requestProperty('RecordContractNotice', 'given_date')),
                    'reason' => [...$this->requestProperty('RecordContractNotice', 'reason'), 'minLength' => 1],
                    'document_id' => self::uploadId('The letter, a PDF uploaded through request_upload_url. Optional.'),
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['contract', 'kind', 'effective_date', 'reason']),
                output: SchemaRef::responseOf('recordContractNotice'),
            )),

            new McpTool(new Operation(
                id: 'requestContractImportUpload',
                title: 'Get an upload URL for a PDF',
                description: 'The first step of importing an agreement or attaching a notice letter: returns a '
                    .'`document_id` and a signed `upload_url`. The PDF\'s bytes never pass through this connection: '
                    .'whoever holds the file PUTs it to `upload_url` (the raw bytes, `Content-Type: application/pdf`, '
                    .'no Authorization header, exactly `file_size` bytes) before it expires. Then name the '
                    .'`document_id` in import_agreement or record_contract_notice, once, within 24 hours.',
                effect: Effect::Upload,
                requirement: new Requirement(scopes: [Scope::ContractsWrite->value]),
                idempotent: false,
                safety: self::retryable('A retry with the key returns the same upload.'),
                rest: new RestBinding('POST', '/contracts/import/uploads', routeName: 'api.v1.contracts.import.uploads', successStatuses: [201]),
                mcp: new McpBinding(name: 'request_upload_url'),
                input: self::input([
                    'file_name' => [
                        ...$this->requestProperty('ContractImportUploadRequest', 'file_name'),
                        'minLength' => 1,
                        'description' => 'The PDF\'s file name, kept with the document.',
                    ],
                    'file_size' => $this->requestProperty('ContractImportUploadRequest', 'file_size'),
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['file_name', 'file_size']),
                output: SchemaRef::responseOf('requestContractImportUpload'),
            )),

            new McpTool(new Operation(
                id: 'importContractDocument',
                title: 'Import a signed agreement',
                description: 'Add an agreement executed elsewhere to the workspace\'s contracts: an original starts a '
                    .'contract, and an amendment, renewal, termination or notice joins the contract named by '
                    .'`contract_id` or `contract_reference`. Upload the PDF first with request_upload_url and pass its '
                    .'`document_id`. Idempotent on `source_system` and `source_id`: importing the same source id again '
                    .'with the same details changes nothing and says `already_imported`. Optionally record the terms '
                    .'it sets, exactly as set_contract_terms would.',
                effect: Effect::LocalWrite,
                requirement: new Requirement(scopes: [Scope::ContractsWrite->value]),
                idempotent: true,
                safety: self::retryable('Also idempotent on (`source_system`, `source_id`).'),
                rest: new RestBinding('POST', '/contracts/import', routeName: 'api.v1.contracts.import', successStatuses: [201, 200]),
                mcp: new McpBinding(name: 'import_agreement'),
                input: self::input([
                    ...$this->requestProperties('ContractImport', [
                        'kind', 'restates', 'executed_date', 'effective_date', 'contract_id', 'contract_reference', 'title',
                        'counterparties',
                    ]),
                    'kind' => [
                        ...$this->requestProperty('ContractImport', 'kind'),
                        'description' => 'What the document is: `original` starts a contract (give `title`) unless the '
                            .'contract named has no original yet; every other kind joins the contract named by '
                            .'`contract_id` or `contract_reference`.',
                    ],
                    'executed_date' => self::date($this->requestProperty('ContractImport', 'executed_date')),
                    'effective_date' => self::date($this->requestProperty('ContractImport', 'effective_date')),
                    'contract_id' => [...self::id('contract'), 'type' => ['string', 'null']],
                    'document_id' => self::uploadId('The agreement, a PDF uploaded through request_upload_url.'),
                    ...$this->requestProperties('ContractImport', [
                        'source_system', 'source_id', 'source_hash', 'source_hash_algorithm', 'terms', 'note',
                    ]),
                    self::IDEMPOTENCY => self::idempotencyKey(false),
                ], ['kind', 'executed_date', 'document_id', 'source_system', 'source_id']),
                output: SchemaRef::responseOf('importContractDocument'),
            )),
        ];
    }

    /**
     * Every write's retry key: an argument here, the `Idempotency-Key` header on the route.
     */
    /**
     * whoami's `limits` ({@see ToolCallLimits::report()}).
     *
     * @return array<string, mixed>
     */
    private static function limitsSchema(): array
    {
        $allowance = static fn (string $meaning, array $extra = [], array $required = []): array => [
            'type' => 'object',
            'description' => $meaning,
            'properties' => [
                'limit' => [
                    'type' => ['integer', 'null'],
                    'description' => 'How many calls the window allows; null when the deployment sets no limit.',
                ],
                'window_seconds' => [
                    'type' => 'integer',
                    'description' => 'The length of the window the calls are counted over, in seconds.',
                ],
                'remaining' => [
                    'type' => ['integer', 'null'],
                    'description' => 'How many are left in the current window, this call counted; null when there is no limit.',
                ],
                ...$extra,
            ],
            'required' => ['limit', 'window_seconds', 'remaining', ...$required],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'description' => 'How many tool calls this connection may make. A call over a limit is refused before it runs, '
                .'as a tool error with code `too_many_requests` and `details.retry_after_seconds`: wait that long, then '
                .'call again. Refused calls are not counted.',
            'properties' => [
                'applies_to' => [
                    'type' => 'string',
                    'enum' => ['credential', 'person'],
                    'description' => '`credential`: this service credential has its own allowance. `person`: the allowance '
                        .'is the person\'s, shared by every agent they have connected.',
                ],
                'tool_calls' => $allowance('Every tool call, whichever tool.'),
                'send_tool_calls' => $allowance(
                    'The tools that email people, counted again on top of `tool_calls`.',
                    ['tools' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'The tools this allowance counts.',
                    ]],
                    ['tools'],
                ),
            ],
            'required' => ['applies_to', 'tool_calls', 'send_tool_calls'],
            'additionalProperties' => false,
        ];
    }

    private static function retryable(string $note): WriteSafety
    {
        return new WriteSafety(idempotencyKey: IdempotencyKey::HeaderAndArgument, note: $note);
    }

    /**
     * @return array<string, mixed>
     */
    private static function idempotencyKey(bool $required): array
    {
        return [
            'type' => 'string',
            'minLength' => 1,
            'maxLength' => 255,
            'description' => ($required ? 'Required. ' : 'Optional; recommended. ')
                .'A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the '
                .'same arguments returns the first result and does nothing again; the same key with different '
                .'arguments is `idempotency_key_reused`. A key is remembered for 24 hours.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function title(string $meaning): array
    {
        return [
            'type' => 'string',
            'minLength' => 1,
            'maxLength' => 255,
            'description' => $meaning.' Recipients see it in their invitation.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => true,
            'description' => 'Values the sender fills in, keyed by field id: text as a string, a checkbox as true or '
                .'false, a date as YYYY-MM-DD. get_template lists under `sender_fields` the fields only the sender can '
                .'fill; sending refuses a `required` one left empty. Signatures, initials and dates signed are never the '
                .'sender\'s to fill.',
        ];
    }

    /**
     * Who signs in each of the template's roles.
     *
     * @return array<string, mixed>
     */
    private function recipients(): array
    {
        $contact = $this->schemas->schema('RecipientContact');
        $contact['additionalProperties'] = false;
        $contact['properties']['id']['description'] = 'The template role\'s id, from get_template (`versions[].recipients[].id`). '
            .'Not a person\'s id.';
        $contact['properties']['name']['maxLength'] = 255;
        $contact['properties']['email']['maxLength'] = 255;

        return [
            'type' => 'array',
            'maxItems' => 50,
            'items' => $contact,
            'description' => 'The person in each role: one entry per role, with their name and email address. A role '
                .'left out keeps what the template or the draft already has.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contractLink(): array
    {
        $link = $this->schemas->schema('ContractLink');
        $link['additionalProperties'] = false;
        $link['properties']['id'] = [...self::id('contract'), 'type' => ['string', 'null']];
        $link['properties']['effective_date'] = self::date($link['properties']['effective_date']);

        return $link;
    }

    /**
     * One property of a REST request body, as the OpenAPI document declares it.
     *
     * @return array<string, mixed>
     */
    private function requestProperty(string $component, string $property): array
    {
        $schema = $this->schemas->schema($component);

        /** @var array<string, mixed> */
        return $schema['properties'][$property];
    }

    /**
     * @param  list<string>  $properties
     * @return array<string, array<string, mixed>>
     */
    private function requestProperties(string $component, array $properties): array
    {
        $chosen = [];

        foreach ($properties as $property) {
            $chosen[$property] = $this->requestProperty($component, $property);
        }

        return $chosen;
    }

    /**
     * A date property held to `YYYY-MM-DD`, which the route requires.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function date(array $schema): array
    {
        return [...$schema, 'pattern' => '^\d{4}-\d{2}-\d{2}$'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function uploadId(string $meaning): array
    {
        return [
            'type' => 'string',
            'pattern' => self::ULID_PATTERN,
            'description' => $meaning.' The `document_id` request_upload_url returned, after the PDF was PUT to its '
                .'`upload_url`. Used once; an unknown, expired or used upload is `not_found`.',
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

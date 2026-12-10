<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Audit\AuditChannel;
use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Integration\Observability\RequestCorrelation;
use Bherila\McpLaravelBridge\Http\InternalAgentApiTransport;
use Bherila\McpLaravelBridge\Mcp\ValidatedCallToolHandler;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use LogicException;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds the MCP server for one authenticated request to `/api/v1/mcp`, for a service
 * credential or an agent holding a person's OAuth token (issue #242) alike.
 *
 * Only the tools this credential may use are registered, so `tools/list` is exactly its share
 * of the catalog, and a call to any other tool is refused before anything runs
 * ({@see WithheldToolHandler}). Each registered tool runs its REST operation in-process with
 * the same credential ({@see RestToolCaller}; for an OAuth token, under the grant already
 * verified here, {@see GrantedAgentApiTransport}), and its result is checked against its output
 * schema before it leaves ({@see ValidatedCallToolHandler}). The send tools are offered only
 * while this connection may send ({@see AgentSendPolicy}), read once per request.
 *
 * Every `tools/call` is also logged, identifiers only ({@see ObservedToolHandler}), and spends
 * one of the caller's tool calls ({@see LimitedToolHandler}, {@see ToolCallLimits}), which
 * whoami reports as `limits`.
 *
 * Stateless: no protocol session is kept, so `initialize` returns no `Mcp-Session-Id` and every
 * request stands alone. Under PHP-FPM there is nothing to keep one in between requests, and
 * nothing these tools do needs one.
 */
final readonly class McpServerFactory
{
    public const NAME = 'esign';

    public const TITLE = 'BWH eSign';

    private const INSTRUCTIONS = <<<'TEXT'
Access to one BWH eSign workspace: its envelopes (agreements out for signature, or completed), templates, and contracts.

This connection belongs to exactly one workspace, and every tool sees that workspace and no other: a service credential's own workspace, or, for a connection a person authorized with OAuth, the workspace they chose when they approved it. There is no workspace argument anywhere. An id that does not exist and an id from another workspace give the same `not_found`.

What a tool may do is what the connection's scopes allow; for a person's connection, only as far as their role in the workspace also allows. Write tools prepare drafts from templates and record contract changes. Sending an envelope, cancelling one and resending an invitation reach people by email. This connection sends, cancels and resends only when it may send (whoami's `agents_may_send`): for a connection a person authorized, when an owner or administrator allows that person's agents to send and the person has not turned it off; for a service credential, when an owner or administrator allows that credential to. Otherwise cancel_envelope and resend_invitation are not offered, and send_envelope asks instead of sending (whoami's `agents_may_request_send`): it records a send request on the draft and answers `approval: pending` with the draft's `console_url`. A person approves the request in the app, and the envelope is sent as them, exactly as the draft stood when you asked, or declines it. Do not edit the draft while you wait: any edit cancels the request. Read `send_request.state` with get_envelope. Signing is never something an agent does: a recipient signs, as a person, in the signing ceremony.

Every write tool takes an `idempotency_key`; send_envelope and cancel_envelope require one. Use a new key for each new action and the same key, with the same arguments, to retry one whose result you did not get: the retry returns the first result and does nothing twice. The same key with different arguments is refused with `idempotency_key_reused`.

Results are the native REST API's JSON (docs/api/native-v1.md). A failed call is a tool error whose text is the REST error, `{"error": {"code", "message", "details"}}`; act on `code`. Lists come a page at a time: while `meta.next_cursor` is a string, call again with it as `cursor` and the same filters.

Documents never pass through this connection as bytes. To import an agreement or attach a notice letter, request_upload_url returns a signed URL: the PDF is PUT there directly, and its `document_id` is then named in import_agreement or record_contract_notice. get_envelope_download_links returns short-lived links to a completed envelope's files; give a link only to the person who asked for it.

Humans sign electronically; the service seals the finished PDF under its own certificate. Do not describe the seal as a signer's certificate.
TEXT;

    public function __construct(
        private McpToolCatalog $catalog,
        private Application $app,
    ) {}

    public function make(Request $request): Server
    {
        $principal = $this->app->make(CurrentPrincipal::class);
        $workspaceId = $principal->workspaceId();

        if (! $principal->isAuthenticated() || $workspaceId === null) {
            throw new LogicException('The MCP server is built only behind the API caller middleware.');
        }

        $availability = $this->catalog->availability();
        $caller = CredentialPrincipal::of($principal);
        $report = $availability->evaluate($caller);
        $mayWrite = $report->isAvailable(McpToolCatalog::SEND_OPERATION);

        $transport = new InternalAgentApiTransport(
            router: $this->app->make(Router::class),
            exceptions: $this->app->make(ExceptionHandler::class),
            outerRequest: $request,
            application: $this->app,
            apiPrefix: '/api/v1',
            allowedHeaders: [McpTool::IDEMPOTENCY_HEADER],
        );
        $grant = $principal->agentGrant();
        $token = $request->bearerToken();

        if ($grant !== null && is_string($token)) {
            $transport = new GrantedAgentApiTransport($transport, $this->app->make(ToolCallGrant::class), $grant, $token);
        }

        $who = McpCaller::of($principal);
        $limits = $this->app->make(ToolCallLimits::class);

        $tools = new RestToolCaller(
            $transport,
            $this->app->make(AuditChannel::class),
            [
                // True exactly when this connection sends: it may send and it holds the scope. A
                // connection that holds the scope and may not send asks instead (issue #252).
                'agents_may_send' => $mayWrite && $caller->maySend(),
                'agents_may_request_send' => $mayWrite && ! $caller->maySend(),
                // Read when whoami runs, so `remaining` counts the whoami call itself.
                'limits' => fn (): array => $limits->report($who, $this->catalog),
            ],
        );

        $logger = new NullLogger;
        $registry = new Registry(logger: $logger);
        $referenceHandler = new ReferenceHandler($this->app);
        $validator = new SchemaValidator(logger: $logger);
        $available = [];

        foreach ($this->catalog->tools() as $name => $tool) {
            if (! $report->isAvailable($tool->operation->id)) {
                continue;
            }

            $available[] = $name;
            $registry->registerTool(
                $this->catalog->definition($tool),
                static function (RequestContext $context) use ($tools, $tool): CallToolResult {
                    $request = $context->getRequest();

                    return $tools->call($tool, $request instanceof CallToolRequest ? self::arguments($request->arguments) : []);
                },
            );
        }

        $version = $this->catalog->version();

        return Server::builder()
            ->setServerInfo(name: self::NAME, version: $version, title: self::TITLE)
            ->setInstructions(self::INSTRUCTIONS."\n\nTools available to this connection: ".($available === [] ? 'none.' : implode(', ', $available).'.'))
            ->setCapabilities(new ServerCapabilities(
                tools: true,
                toolsListChanged: false,
                resources: false,
                resourcesSubscribe: false,
                resourcesListChanged: false,
                prompts: false,
                promptsListChanged: false,
                logging: false,
                completions: false,
            ))
            ->setLogger($logger)
            ->setContainer($this->app)
            ->setRegistry($registry)
            ->setReferenceHandler($referenceHandler)
            ->addRequestHandler(new ObservedToolHandler(
                new WithheldToolHandler(
                    new LimitedToolHandler(
                        new ValidatedCallToolHandler(
                            new CallToolHandler($registry, $referenceHandler, $logger, $validator),
                            $registry,
                            $validator,
                            array_fill_keys($available, $version),
                            $logger,
                        ),
                        $this->catalog,
                        $limits,
                        $who,
                    ),
                    $this->catalog,
                    $availability,
                    $caller,
                ),
                $this->catalog,
                $who,
                $this->toolLog(),
                $this->app->make(RequestCorrelation::class),
            ))
            ->build();
    }

    /** Where each tool call's log line goes: `esign.mcp.log_channel`, or the default channel. */
    private function toolLog(): LoggerInterface
    {
        $channel = config('esign.mcp.log_channel');

        return Log::channel(is_string($channel) && $channel !== '' ? $channel : null);
    }

    /**
     * The arguments as plain PHP values at every depth: the SDK keeps a JSON object as `stdClass`.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function arguments(array $arguments): array
    {
        /** @var array<string, mixed> */
        return json_decode(json_encode($arguments, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }
}

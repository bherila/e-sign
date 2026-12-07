<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Credentials\ServiceCredential;
use App\Http\Middleware\AuthenticateServiceCredential;
use Bherila\McpLaravelBridge\Http\InternalAgentApiTransport;
use Bherila\McpLaravelBridge\Mcp\ValidatedCallToolHandler;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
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
use Psr\Log\NullLogger;
use stdClass;

/**
 * Builds the MCP server for one authenticated request to `/api/v1/mcp`.
 *
 * Only the tools this credential may use are registered, so `tools/list` is exactly its share
 * of the catalog, and a call to any other tool is refused before anything runs
 * ({@see WithheldToolHandler}). Each registered tool runs its REST operation in-process with
 * the same credential ({@see RestToolCaller}), and its result is checked against its output
 * schema before it leaves ({@see ValidatedCallToolHandler}).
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
Read access to one BWH eSign workspace: its envelopes (agreements out for signature, or completed), templates, and contracts.

The credential this connection uses belongs to exactly one workspace, and every tool sees that workspace and no other. There is no workspace argument anywhere. An id that does not exist and an id from another workspace give the same `not_found`.

Every tool only reads. Nothing here sends, signs, cancels, or changes anything, and signing is never something an agent does: a recipient signs, as a person, in the signing ceremony.

Results are the native REST API's JSON (docs/api/native-v1.md). A failed call is a tool error whose text is the REST error, `{"error": {"code", "message", "details"}}`; act on `code`. Lists come a page at a time: while `meta.next_cursor` is a string, call again with it as `cursor` and the same filters.

Documents are never returned as bytes. get_envelope_download_links returns short-lived links to a completed envelope's files; give a link only to the person who asked for it.

Humans sign electronically; the service seals the finished PDF under its own certificate. Do not describe the seal as a signer's certificate.
TEXT;

    public function __construct(
        private McpToolCatalog $catalog,
        private Application $app,
    ) {}

    public function make(Request $request): Server
    {
        $credential = $request->attributes->get(AuthenticateServiceCredential::CREDENTIAL_ATTRIBUTE);

        if (! $credential instanceof ServiceCredential) {
            throw new LogicException('The MCP server is built only behind the service-credential middleware.');
        }

        $principal = new CredentialPrincipal($credential);
        $availability = $this->catalog->availability();
        $report = $availability->evaluate($principal);

        $caller = new RestToolCaller(new InternalAgentApiTransport(
            router: $this->app->make(Router::class),
            exceptions: $this->app->make(ExceptionHandler::class),
            outerRequest: $request,
            application: $this->app,
            apiPrefix: '/api/v1',
        ));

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
                static function (RequestContext $context) use ($caller, $tool): CallToolResult {
                    $request = $context->getRequest();

                    return $caller->call($tool, $request instanceof CallToolRequest ? self::arguments($request->arguments) : []);
                },
            );
        }

        $version = $this->catalog->version();

        return Server::builder()
            ->setServerInfo(name: self::NAME, version: $version, title: self::TITLE)
            ->setInstructions(self::INSTRUCTIONS."\n\nTools available to this credential: ".($available === [] ? 'none.' : implode(', ', $available).'.'))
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
            ->addRequestHandler(new WithheldToolHandler(
                new ValidatedCallToolHandler(
                    new CallToolHandler($registry, $referenceHandler, $logger, $validator),
                    $registry,
                    $validator,
                    array_fill_keys($available, $version),
                    $logger,
                ),
                $this->catalog,
                $availability,
                $principal,
            ))
            ->build();
    }

    /**
     * The arguments as plain PHP values: the SDK keeps a nested JSON object as `stdClass`.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function arguments(array $arguments): array
    {
        $plain = [];

        foreach ($arguments as $name => $value) {
            $plain[(string) $name] = $value instanceof stdClass ? get_object_vars($value) : $value;
        }

        return $plain;
    }
}

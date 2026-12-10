<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Bherila\McpLaravelBridge\Capabilities\Availability;
use Bherila\McpLaravelBridge\Capabilities\WithheldReason;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;

/**
 * Answers a call to a tool this credential may not use the way the REST API answers the route.
 *
 * A withheld tool is not registered, so `tools/list` never shows it. Called by name anyway, the
 * SDK would say only that no such tool exists, which is true of a misspelling and misleading
 * for a tool the credential simply lacks the scope for. This answers that case as the route
 * would: a tool error carrying `insufficient_scope` and the scope to ask an operator for. A send
 * tool this connection may not use is refused with `agent_send_disabled`, as the REST API
 * refuses the same operation to a person's agent. A name that is not a tool at all still gets the
 * SDK's answer.
 *
 * @implements RequestHandlerInterface<CallToolResult>
 */
final readonly class WithheldToolHandler implements RequestHandlerInterface
{
    /**
     * @param  RequestHandlerInterface<CallToolResult>  $inner
     */
    public function __construct(
        private RequestHandlerInterface $inner,
        private McpToolCatalog $catalog,
        private Availability $availability,
        private CredentialPrincipal $principal,
    ) {}

    public function supports(Request $request): bool
    {
        return $this->inner->supports($request);
    }

    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        if (! $request instanceof CallToolRequest) {
            return $this->inner->handle($request, $session);
        }

        $tool = $this->catalog->find($request->name);
        $withheld = $tool === null ? null : $this->availability->withheld($this->principal, $tool->operation->id);

        if ($withheld === null) {
            return $this->inner->handle($request, $session);
        }

        $error = match (true) {
            $withheld->reason === WithheldReason::Policy && $withheld->detail === AgentSendPolicy::DISABLED => [
                'code' => AgentSendPolicy::DISABLED,
                'message' => "This connection may not cancel envelopes or resend invitations, so {$request->name} is not "
                    .'available. An owner or administrator decides whether a person\'s agents, or a service credential, '
                    .'may send; until then, a person does it in the app. send_envelope still works: it asks a person to '
                    .'approve the send.',
            ],
            $withheld->reason === WithheldReason::MissingScope => [
                'code' => 'insufficient_scope',
                'message' => "This API credential is not granted '{$withheld->detail}'.",
                'details' => ['required_scope' => $withheld->detail],
            ],
            default => [
                'code' => 'insufficient_scope',
                'message' => "The {$request->name} tool is not available to this API credential.",
            ],
        };

        return new Response($request->getId(), CallToolResult::error([
            new TextContent(json_encode(['error' => $error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ]));
    }
}

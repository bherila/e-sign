<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;

/**
 * Spends one of the caller's tool calls ({@see ToolCallLimits}) before a call runs, and refuses
 * it, as a tool error with the REST API's 429 body, when there is none left.
 *
 * Inside {@see WithheldToolHandler}, so a tool the caller may not use is refused for that reason
 * and costs nothing; outside the input validation, so a call with bad arguments still counts (a
 * loop of them is still a loop).
 *
 * @implements RequestHandlerInterface<CallToolResult>
 */
final readonly class LimitedToolHandler implements RequestHandlerInterface
{
    /**
     * @param  RequestHandlerInterface<CallToolResult>  $inner
     */
    public function __construct(
        private RequestHandlerInterface $inner,
        private McpToolCatalog $catalog,
        private ToolCallLimits $limits,
        private McpCaller $caller,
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

        $refusal = $this->limits->attempt($this->caller, $this->catalog->find($request->name)?->sends() ?? false);

        if ($refusal === null) {
            return $this->inner->handle($request, $session);
        }

        return new Response($request->getId(), CallToolResult::error([
            new TextContent(json_encode(['error' => $refusal], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        ]));
    }
}

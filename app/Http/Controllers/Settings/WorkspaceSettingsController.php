<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Identity\Agents\AgentSendSetting;
use App\Domain\Identity\Agents\McpAccessSetting;
use App\Domain\Identity\Branding\BrandingService;
use App\Domain\Identity\Branding\BrandResolver;
use App\Domain\Identity\Branding\LogoRejected;
use App\Domain\Identity\Branding\LogoStore;
use App\Domain\Identity\Branding\WorkspaceBranding;
use App\Domain\Identity\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\DestroyLogoRequest;
use App\Http\Requests\Settings\ShowWorkspaceSettingsRequest;
use App\Http\Requests\Settings\StoreLogoRequest;
use App\Http\Requests\Settings\UpdateAgentSettingsRequest;
use App\Http\Requests\Settings\UpdateBrandingRequest;
use App\Http\Requests\Settings\UpdateMcpAccessRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A workspace's Settings page: how it presents itself to the people it sends agreements to,
 * whether agents may reach its MCP endpoint at all, and whether they may send its envelopes.
 *
 * Every rule is BrandingService's, LogoStore's, McpAccessSetting's and AgentSendSetting's; this
 * resolves the request, calls them, and answers with the page's state.
 */
class WorkspaceSettingsController extends Controller
{
    public function __construct(
        private readonly BrandingService $branding,
        private readonly BrandResolver $brands,
        private readonly AgentSendSetting $agents,
        private readonly McpAccessSetting $mcpAccess,
    ) {}

    public function edit(ShowWorkspaceSettingsRequest $request): View|JsonResponse
    {
        $payload = $this->payload($request->workspace());

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('settings.edit', [
            'title' => 'Settings',
            'workspace' => $request->workspace(),
            'payload' => $payload,
        ]);
    }

    public function updateBranding(UpdateBrandingRequest $request): JsonResponse
    {
        $this->branding->update($request->workspace(), $request->currentUser(), $request->values());

        return response()->json($this->payload($request->workspace()));
    }

    public function storeLogo(StoreLogoRequest $request): JsonResponse
    {
        $file = $request->file('logo');
        $bytes = $file === null || is_array($file) ? '' : (string) file_get_contents($file->getRealPath());

        try {
            $this->branding->replaceLogo($request->workspace(), $request->currentUser(), $bytes);
        } catch (LogoRejected $rejected) {
            return response()->json([
                'message' => $rejected->getMessage(),
                'errors' => ['logo' => [$rejected->getMessage()]],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json($this->payload($request->workspace()));
    }

    public function destroyLogo(DestroyLogoRequest $request): JsonResponse
    {
        $this->branding->removeLogo($request->workspace(), $request->currentUser());

        return response()->json($this->payload($request->workspace()));
    }

    public function updateAgents(UpdateAgentSettingsRequest $request): JsonResponse
    {
        $this->agents->change($request->workspace(), $request->currentUser(), $request->agentsMaySend());

        return response()->json($this->payload($request->workspace()));
    }

    public function updateMcpAccess(UpdateMcpAccessRequest $request): JsonResponse
    {
        $this->mcpAccess->change($request->workspace(), $request->currentUser(), $request->mcpEnabled());

        return response()->json($this->payload($request->workspace()));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Workspace $workspace): array
    {
        $this->brands->forget($workspace);
        $row = $this->branding->current($workspace);
        $brand = $this->brands->forWorkspace($workspace);
        $deployment = $this->brands->deployment();
        $hasLogo = $row instanceof WorkspaceBranding && $row->hasLogo();

        return [
            'workspace' => [
                'publicId' => $workspace->public_id,
                'name' => $workspace->name,
            ],
            'branding' => [
                'displayName' => $row?->display_name,
                'emailFromName' => $row?->email_from_name,
                'emailReplyTo' => $row?->email_reply_to,
                'supportText' => $row?->support_text,
                'logo' => $hasLogo ? [
                    'url' => LogoStore::urlFor((string) $row->logo_sha256, (string) $row->logo_mime_type),
                    'width' => $row->logo_width,
                    'height' => $row->logo_height,
                ] : null,
            ],
            // What a blank field falls back to, so the form can say so.
            'defaults' => [
                'displayName' => $workspace->name,
                'supportText' => $deployment->supportText,
                'productName' => $deployment->productName,
            ],
            // What recipients will see, resolved exactly as signing pages and mail resolve it.
            'preview' => $brand->toArray() + [
                'emailFromName' => $brand->emailFromName,
                'emailReplyTo' => $brand->emailReplyTo,
            ],
            'limits' => [
                'logoMaxBytes' => (int) config('esign.branding.logo_max_bytes', 524_288),
                'logoMaxWidth' => (int) config('esign.branding.logo_max_width', 2000),
                'logoMaxHeight' => (int) config('esign.branding.logo_max_height', 1000),
                'text' => BrandingService::TEXT_FIELDS,
            ],
            // What agents connected through the MCP endpoint may do (docs/api/mcp-v1.md).
            'agents' => [
                'maySend' => $this->agents->allows($workspace),
                'mcpEnabled' => $this->mcpAccess->allows($workspace),
            ],
            'urls' => [
                'branding' => route('workspace-settings.branding.update', ['workspace' => $workspace->public_id]),
                'logo' => route('workspace-settings.logo.store', ['workspace' => $workspace->public_id]),
                'agents' => route('workspace-settings.agents.update', ['workspace' => $workspace->public_id]),
                'mcpAccess' => route('workspace-settings.mcp.update', ['workspace' => $workspace->public_id]),
                'connectedAgents' => route('connected-agents.index', ['workspace' => $workspace->public_id]),
            ],
        ];
    }
}

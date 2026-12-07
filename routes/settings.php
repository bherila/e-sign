<?php

declare(strict_types=1);

use App\Http\Controllers\Branding\LogoController;
use App\Http\Controllers\Settings\WorkspaceSettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Workspace settings and branding
|--------------------------------------------------------------------------
|
| The Settings page and its actions declare `web` + `auth` like every other
| signed-in workspace route. Authorization is the Form Request's: the workspace
| is resolved inside the caller's memberships and the `update` permission is
| checked, so an owner or administrator can change how the workspace presents
| itself, whether agents may reach its MCP endpoint and send its envelopes,
| and nobody else can.
|
| The logo route is deliberately outside that stack: logos appear on guest
| signing pages, are not secret, and are addressed by the digest of their
| bytes (App\Http\Controllers\Branding\LogoController).
|
*/

Route::middleware(['web', 'auth', 'provider-session'])
    ->prefix('workspaces/{workspace}/settings')
    ->whereUlid('workspace')
    ->name('workspace-settings.')
    ->group(function (): void {
        Route::get('/', [WorkspaceSettingsController::class, 'edit'])->name('edit');
        Route::put('/branding', [WorkspaceSettingsController::class, 'updateBranding'])->name('branding.update');
        Route::post('/branding/logo', [WorkspaceSettingsController::class, 'storeLogo'])
            ->middleware('throttle:document-uploads')
            ->name('logo.store');
        Route::delete('/branding/logo', [WorkspaceSettingsController::class, 'destroyLogo'])->name('logo.destroy');
        // "Agents may send envelopes" (App\Domain\Identity\Agents\AgentSendSetting).
        Route::put('/agents', [WorkspaceSettingsController::class, 'updateAgents'])->name('agents.update');
        // "MCP access", the workspace's own MCP kill switch (App\Domain\Identity\Agents\McpAccessSetting).
        Route::put('/mcp', [WorkspaceSettingsController::class, 'updateMcpAccess'])->name('mcp.update');
    });

Route::get('/branding/logos/{sha256}.{extension}', [LogoController::class, 'show'])
    ->where(['sha256' => '[0-9a-f]{64}', 'extension' => 'png|jpg'])
    ->name('branding.logo');

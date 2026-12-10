<?php

declare(strict_types=1);

use App\Http\Controllers\Agents\ConnectedAgentsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Connected agents (issue #243)
|--------------------------------------------------------------------------
|
| The OAuth connections agents hold in a workspace and the service credentials
| that may reach its MCP endpoint, with the disconnect and the revoke, each
| credential's "may send", and the viewer's own agent permissions
| (docs/operations/workspace-settings.md, "Connected agents").
|
| `web` + `auth` + `provider-session` like every signed-in workspace route.
| Authorization is the Form Requests': the workspace is resolved inside the
| caller's memberships (another workspace is a 404), every member may see and
| disconnect their own connections, and owners and administrators everyone's,
| and the credentials. Connections and credentials are looked up inside the
| workspace, so an id from another one is a 404 too.
|
| These are deliberately not bherila/auth-laravel's credential routes
| (`account/api-credentials`): those are per person across all of their
| connections, and a connection here belongs to one workspace.
|
*/

Route::middleware(['web', 'auth', 'provider-session'])
    ->prefix('workspaces/{workspace}/agents')
    ->whereUlid(['workspace', 'connection'])
    ->where(['credential' => 'esk_[a-z0-9]{12}'])
    ->name('connected-agents.')
    ->group(function (): void {
        Route::get('/', [ConnectedAgentsController::class, 'index'])->name('index');
        Route::delete('/connections/{connection}', [ConnectedAgentsController::class, 'disconnect'])
            ->name('connections.destroy');
        Route::delete('/credentials/{credential}', [ConnectedAgentsController::class, 'revokeCredential'])
            ->name('credentials.destroy');
        // Whether a credential's MCP send tools are offered; owners and administrators (issue #249).
        Route::put('/credentials/{credential}/send', [ConnectedAgentsController::class, 'updateCredentialSend'])
            ->name('credentials.send.update');
        // The viewer's own agent permissions in this workspace, every member for themselves.
        Route::put('/permissions', [ConnectedAgentsController::class, 'updateOwnPermissions'])
            ->name('permissions.update');
    });

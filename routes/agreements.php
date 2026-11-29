<?php

declare(strict_types=1);

use App\Http\Controllers\Agreements\AgreementListController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The sender's agreements (issue #174)
|--------------------------------------------------------------------------
|
| Signed-in pages over the same domain services the native API uses
| (App\Domain\Integration\Native\EnvelopeService and EnvelopeCatalog): one
| state machine, two front doors. Authorization is each Form Request's: the
| workspace is resolved inside the caller's memberships and the action's
| permission is checked, so an outsider gets 404 and a member without the
| permission 403.
|
*/

Route::middleware(['web', 'auth', 'provider-session'])
    ->prefix('workspaces/{workspace}/agreements')
    ->whereUlid(['workspace', 'envelope'])
    ->name('agreements.')
    ->group(function (): void {
        Route::get('/', [AgreementListController::class, 'index'])->name('index');
    });

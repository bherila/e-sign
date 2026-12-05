<?php

declare(strict_types=1);

use App\Http\Controllers\Contracts\ContractController;
use App\Http\Controllers\Contracts\ContractImportController;
use App\Http\Controllers\Contracts\ContractListController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| A workspace's contracts (docs/contracts/README.md)
|--------------------------------------------------------------------------
|
| Signed-in pages over the same catalog the native API uses
| (App\Domain\Integration\Native\ContractCatalog). Authorization is each Form
| Request's, as on the agreements pages: the workspace is resolved inside the
| caller's memberships and the permission is checked, so an outsider gets 404.
| Every role may read contracts, the auditor included; recording terms is
| `manageContracts` (owner, admin, sender) and goes through the same service as
| the native API's terms endpoint. Importing an agreement executed elsewhere is
| `manageContracts` too, through the native API's import service; reading an
| imported document back is open to every role, like the contract itself.
|
*/

Route::middleware(['web', 'auth', 'provider-session'])
    ->prefix('workspaces/{workspace}/contracts')
    ->whereUlid(['workspace', 'contract', 'instrument'])
    ->name('contracts.')
    ->group(function (): void {
        Route::get('/', [ContractListController::class, 'index'])->name('index');
        Route::get('/import', [ContractImportController::class, 'create'])->name('import');
        Route::post('/import', [ContractImportController::class, 'store'])->name('import.store');
        Route::get('/{contract}', [ContractController::class, 'show'])->name('show');
        Route::post('/{contract}/instruments/{instrument}/terms', [ContractController::class, 'setTerms'])
            ->name('terms.store');
        Route::get('/{contract}/instruments/{instrument}/document', [ContractImportController::class, 'document'])
            ->name('instruments.document');
    });

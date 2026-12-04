<?php

use App\Http\Controllers\Drafting\DraftController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Drafting routes (docs/preparation/drafting.md)
|--------------------------------------------------------------------------
|
| Saved Markdown and LaTeX drafts, their previews, and drafts rendered into
| documents. Authorization is in each Form Request (WorkspaceDraftRequest),
| which resolves the workspace inside the caller's memberships: reading drafts
| takes `view`, saving them `createTemplates`, and previewing or rendering
| `createEnvelopes`, as an upload does.
|
| Previewing and rendering run an engine synchronously inside the request, so
| both share the upload throttle: each costs a process and up to the drafting
| deadline.
|
*/

Route::middleware(['web', 'auth', 'provider-session'])
    ->prefix('workspaces/{workspace}')
    ->whereUlid(['workspace', 'draft'])
    ->name('drafts.')
    ->group(function (): void {
        Route::get('/drafts', [DraftController::class, 'index'])->name('index');
        Route::post('/drafts', [DraftController::class, 'store'])->name('store');

        Route::post('/drafts/preview', [DraftController::class, 'preview'])
            ->middleware('throttle:document-uploads')
            ->name('preview');

        Route::post('/drafts/render', [DraftController::class, 'render'])
            ->middleware('throttle:document-uploads')
            ->name('render');

        Route::get('/drafts/{draft}', [DraftController::class, 'show'])->name('show');
        Route::patch('/drafts/{draft}', [DraftController::class, 'update'])->name('update');
        Route::delete('/drafts/{draft}', [DraftController::class, 'destroy'])->name('destroy');
    });

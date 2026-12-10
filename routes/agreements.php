<?php

declare(strict_types=1);

use App\Domain\Integration\Native\ArtifactLocator;
use App\Http\Controllers\Agreements\AgreementComposeController;
use App\Http\Controllers\Agreements\AgreementController;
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
        Route::get('/new', [AgreementComposeController::class, 'create'])->name('create');
        Route::post('/', [AgreementComposeController::class, 'store'])->name('store');
        Route::get('/{envelope}/edit', [AgreementComposeController::class, 'edit'])->name('edit');
        Route::patch('/{envelope}', [AgreementComposeController::class, 'update'])->name('update');

        Route::get('/{envelope}', [AgreementController::class, 'show'])->name('show');
        Route::get('/{envelope}/events', [AgreementController::class, 'events'])->name('events');
        Route::post('/{envelope}/send', [AgreementController::class, 'send'])->name('send');
        Route::post('/{envelope}/cancel', [AgreementController::class, 'cancel'])->name('cancel');

        // An agent's request to send this draft (issue #252): approving sends it as the signed-in
        // person; declining closes the request with an optional reason the agent can read.
        Route::post('/{envelope}/send-requests/{sendRequest}/approve', [AgreementController::class, 'approveSendRequest'])
            ->whereUlid('sendRequest')
            ->name('send-requests.approve');
        Route::post('/{envelope}/send-requests/{sendRequest}/decline', [AgreementController::class, 'declineSendRequest'])
            ->whereUlid('sendRequest')
            ->name('send-requests.decline');
        // A fresh invitation to the recipient being waited on (InvitationResender). Throttled
        // as well as cooled down per recipient: the cooldown protects the recipient's inbox,
        // the throttle protects the mail queue from one session.
        Route::post('/{envelope}/recipients/{recipient}/resend-invitation', [AgreementController::class, 'resendInvitation'])
            ->whereUlid('recipient')
            ->middleware('throttle:30,1')
            ->name('recipients.resend-invitation');

        // Correct a recipient's name or address after send, before they acted
        // (docs/delivery/mail.md). A changed address withdraws the old link and re-invites.
        Route::patch('/{envelope}/recipients/{recipient}/contact', [AgreementController::class, 'correctContact'])
            ->whereUlid('recipient')
            ->middleware('throttle:30,1')
            ->name('recipients.correct-contact');

        // Attachments, streamed through the app (docs/BLOB_STORAGE.md). The artifact id's shape
        // belongs to finalization, so it is constrained to a safe class rather than a ULID, and
        // one without `.` (ArtifactLocator::ID_PATTERN).
        Route::get('/{envelope}/artifacts/{artifact}/download', [AgreementController::class, 'download'])
            ->where('artifact', ArtifactLocator::ID_PATTERN)
            ->name('artifacts.download');
        Route::get('/{envelope}/evidence-bundle', [AgreementController::class, 'bundle'])->name('evidence-bundle');
    });

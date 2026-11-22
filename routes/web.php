<?php

use App\Http\Controllers\Teams\AcceptInvitationController;
use App\Http\Controllers\Teams\CurrentTeamController;
use App\Http\Controllers\Teams\ProviderAccountController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

    Route::get('teams/create', [TeamController::class, 'create'])->name('teams.create');
    Route::post('teams', [TeamController::class, 'store'])->name('teams.store');
    Route::put('current-team', [CurrentTeamController::class, 'update'])->name('current-team.update');

    Route::prefix('teams/{team}')->name('teams.')->group(function () {
        Route::get('settings', [TeamController::class, 'show'])->name('show');
        Route::delete('/', [TeamController::class, 'destroy'])->name('destroy');
        Route::post('invitations', [TeamInvitationController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('invitations.store');
        Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('invitations.destroy');
        Route::get('providers', [ProviderAccountController::class, 'index'])->name('providers.index');
        Route::post('providers', [ProviderAccountController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('providers.store');
        Route::delete('providers/{account}', [ProviderAccountController::class, 'destroy'])->name('providers.destroy');
        Route::put('members/{member}', [TeamMemberController::class, 'update'])->name('members.update');
        Route::delete('members/{member}', [TeamMemberController::class, 'destroy'])->name('members.destroy');
    });

    Route::get('invitations/{invitation}', [AcceptInvitationController::class, 'show'])->name('invitations.show');
    Route::post('invitations/{invitation}/accept', [AcceptInvitationController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('invitations.accept');
});

require __DIR__.'/settings.php';

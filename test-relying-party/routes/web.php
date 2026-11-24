<?php

use App\Http\Controllers\HomeController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TeamInviteController;
use Illuminate\Support\Facades\Route;
use Lanyard\Connect\Http\Middleware\RequireRecentVerification;

// Signing in and out, and back-channel logout, are lanyard/connect's routes.
Route::get('/', HomeController::class)->name('home');

Route::middleware('auth')->group(function () {
    Route::view('/danger-zone', 'danger-zone')->middleware(RequireRecentVerification::class)->name('danger-zone');

    Route::get('/teams', [TeamController::class, 'index'])->name('teams.index');
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');
    Route::get('/teams/{team}', [TeamController::class, 'show'])->name('teams.show');
    Route::post('/teams/{team}/invites', [TeamInviteController::class, 'store'])->middleware('throttle:5,10')->name('teams.invites.store');

    // Signing in through the IdP first, then back here (url.intended).
    Route::get('/invites/{token}', [TeamInviteController::class, 'show'])->name('invites.show');
    Route::post('/invites/{token}', [TeamInviteController::class, 'accept'])->name('invites.accept');
});

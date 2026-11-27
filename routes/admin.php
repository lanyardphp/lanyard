<?php

use Illuminate\Support\Facades\Route;

// The admin console. Every page wants a second factor and a verification
// from the last 15 minutes; then the admin middleware wants an admin role
// active now, or sends someone eligible to activate one.
Route::middleware(['auth', 'verified', 'keyring:aal2', 'keyring.fresh:15m'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::inertia('activate', 'admin/activate')->middleware('admin:eligible')->name('activate');

        Route::middleware('admin')->group(function () {
            Route::inertia('/', 'admin/home')->name('home');
        });
    });

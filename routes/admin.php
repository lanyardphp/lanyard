<?php

use App\Http\Controllers\Admin\AccessRequestsController;
use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\AppsController;
use App\Http\Controllers\Admin\AssignmentsController;
use App\Http\Controllers\Admin\GroupsController;
use App\Http\Controllers\Admin\LockoutsController;
use App\Http\Controllers\Admin\MinimumLevelsController;
use App\Http\Controllers\Admin\PeopleController;
use App\Http\Controllers\Admin\SigningKeysController;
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
            Route::get('people', [PeopleController::class, 'index'])->name('people');
            Route::post('people/invite', [PeopleController::class, 'invite'])->name('people.invite');
            Route::get('people/{person}', [PeopleController::class, 'show'])->name('people.show');
            // A session by Keyring's handle for it, which leads nowhere but to the person's own.
            Route::delete('people/{person}/sessions/{session}', [PeopleController::class, 'endSession'])->name('sessions.destroy');
            Route::delete('people/{person}/sessions', [PeopleController::class, 'endSessions'])->name('sessions.destroy-all');
            Route::post('people/{person}/unlock', [LockoutsController::class, 'unlock'])->name('people.unlock');
            // Offboarding and letting someone sign in again want a verification from the last 5 minutes.
            Route::post('people/{person}/offboard', [PeopleController::class, 'offboard'])->middleware('keyring.fresh:5m')->name('people.offboard');
            Route::post('people/{person}/enable', [PeopleController::class, 'enable'])->middleware('keyring.fresh:5m')->name('people.enable');
            Route::get('lockouts', [LockoutsController::class, 'index'])->name('lockouts');
            Route::get('minimum-levels', [MinimumLevelsController::class, 'index'])->name('minimums');
            Route::get('groups', [GroupsController::class, 'index'])->name('groups');
            Route::post('groups', [GroupsController::class, 'store'])->name('groups.store');
            Route::get('groups/{group}', [GroupsController::class, 'show'])->name('groups.show');
            Route::patch('groups/{group}', [GroupsController::class, 'rename'])->name('groups.rename');
            Route::delete('groups/{group}', [GroupsController::class, 'destroy'])->name('groups.destroy');
            Route::patch('groups/{group}/minimum', [GroupsController::class, 'setMinimum'])->name('groups.minimum');
            Route::post('groups/{group}/members', [GroupsController::class, 'addMember'])->name('members.store');
            Route::delete('groups/{group}/members/{person}', [GroupsController::class, 'removeMember'])->name('members.destroy');
            Route::get('apps', [AppsController::class, 'index'])->name('apps');
            Route::inertia('apps/new', 'admin/apps/create')->name('apps.create');
            Route::post('apps', [AppsController::class, 'store'])->name('apps.store');
            // An app's ID is a UUID, or the URL of its metadata document.
            Route::get('apps/{client}', [AppsController::class, 'show'])->where('client', '.+')->name('apps.show');
            Route::patch('apps/{client}/access', [AppsController::class, 'updateAccess'])->where('client', '.+')->name('apps.access');
            Route::patch('apps/{client}/settings', [AppsController::class, 'updateSettings'])->where('client', '.+')->name('apps.settings');
            Route::post('apps/{client}/secret', [AppsController::class, 'rotateSecret'])->where('client', '.+')->name('apps.secret');
            Route::post('apps/{client}/retire', [AppsController::class, 'retire'])->where('client', '.+')->name('apps.retire');
            // Who the app admits: a person, or a group (acting on the app's access, not on the group).
            Route::post('apps/{client}/people', [AssignmentsController::class, 'storePerson'])->where('client', '.+')->name('assignments.store');
            Route::delete('apps/{client}/people/{person}', [AssignmentsController::class, 'destroyPerson'])->where('client', '.+')->name('assignments.destroy');
            Route::post('apps/{client}/groups', [AssignmentsController::class, 'storeGroup'])->where('client', '.+')->name('assignments.groups.store');
            Route::delete('apps/{client}/groups/{group}', [AssignmentsController::class, 'destroyGroup'])->where('client', '.+')->name('assignments.groups.destroy');
            Route::get('agents', [AppsController::class, 'agents'])->name('agents');
            Route::get('requests', [AccessRequestsController::class, 'index'])->name('requests');
            // A request, and a person's own access, under the app it's for.
            Route::post('apps/{client}/requests/{accessRequest}/approve', [AccessRequestsController::class, 'approve'])->where('client', '.+')->name('requests.approve');
            Route::post('apps/{client}/requests/{accessRequest}/decline', [AccessRequestsController::class, 'decline'])->where('client', '.+')->name('requests.decline');
            Route::patch('apps/{client}/people/{person}/until', [AccessRequestsController::class, 'extendAssignment'])->where('client', '.+')->name('assignments.extend');
            Route::patch('groups/{group}/members/{person}/until', [AccessRequestsController::class, 'extendMembership'])->name('members.extend');
            Route::get('activity', [ActivityController::class, 'index'])->name('activity');
            // A plain form post, so the browser downloads the answer; it wants a verification from the last 5 minutes.
            Route::post('activity/export', [ActivityController::class, 'export'])->middleware('keyring.fresh:5m')->name('activity.export');
            Route::get('keys', [SigningKeysController::class, 'index'])->name('keys');
            Route::post('keys/rotate', [SigningKeysController::class, 'rotate'])->name('keys.rotate');
            // Revoking wants a verification from the last 5 minutes.
            Route::post('keys/{kid}/revoke', [SigningKeysController::class, 'revoke'])->middleware('keyring.fresh:5m')->name('keys.revoke');
        });
    });

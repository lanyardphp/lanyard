<?php

namespace App\Http\Controllers;

use App\Support\DemoLocator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Keyring\Devices\HeaderLocator;
use Keyring\Devices\NullLocator;
use Keyring\Login\Verification;
use Keyring\Sessions\SessionAssurance;
use Keyring\Sessions\Sessions;
use Lanyard\Access\Launcher;
use Lanyard\Lanyard;

class DashboardController extends Controller
{
    /**
     * The "things to try" cards. A few depend on how the app was started,
     * so the cards say which settings are on.
     */
    public function __invoke(Request $request, Launcher $launcher, Sessions $sessions, SessionAssurance $assurance): Response
    {
        [$grants, $clients] = [Lanyard::table('grants'), Lanyard::table('clients')];
        $userId = (string) $request->user()->id;

        $signedInAt = $sessions->current($request)?->authenticatedAt;

        return Inertia::render('dashboard', [
            // When this session signed in, what it has proved and the level
            // that reaches, as Keyring counts it.
            'session' => [
                'signedInAt' => $signedInAt === null ? null : Date::createFromTimestamp($signedInAt)->toIso8601String(),
                'factors' => array_values(array_unique(array_map(fn (Verification $verification) => $verification->factor, $assurance->all()))),
                'assurance' => $assurance->level()->name,
            ],
            // The apps this account may open from here, and those it may ask
            // to use (Lanyard's launcher).
            'yourApps' => [
                'open' => $launcher->appsFor($userId),
                'requestable' => $launcher->requestableBy($userId),
            ],
            // The apps signed in to with this account (OpenID Connect).
            'connectedApps' => DB::table("{$grants} as grants")
                ->join("{$clients} as clients", 'clients.id', '=', 'grants.client_id')
                ->where('grants.user_id', $userId)
                ->where('clients.revoked', false)
                ->orderByDesc('grants.updated_at')
                ->get(['grants.client_id', 'clients.name', 'grants.created_at', 'grants.updated_at'])
                ->map(fn (object $app) => [
                    'clientId' => $app->client_id,
                    'name' => $app->name,
                    'firstSignedInAt' => Date::parse($app->created_at)->toIso8601String(),
                    'lastSignedInAt' => Date::parse($app->updated_at)->toIso8601String(),
                ]),
            'demoSettings' => [
                'locator' => match (config('keyring.devices.locator')) {
                    NullLocator::class => null,
                    HeaderLocator::class => 'cloudflare',
                    DemoLocator::class => 'demo',
                    default => 'other',
                },
                // Sign ins are only checked with BREACHED_PASSWORD_CHECK=true.
                // New passwords are also checked by Keyring's default (null)
                // in production.
                'breachCheck' => [
                    'signIns' => config('keyring.passwords.uncompromised') === true,
                    'newPasswords' => config('keyring.passwords.uncompromised') ?? app()->isProduction(),
                ],
                // The /emails previews only exist while running locally.
                'emailPreviews' => app()->isLocal(),
            ],
        ]);
    }
}

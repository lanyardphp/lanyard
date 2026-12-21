<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// ponytail: demo hack so one codebase serves two relying parties. Host
// test-relying-party-b.test reads .env.b (its own name, database, client and
// session cookie); everything else reads .env. Artisan targets B with --env=b.
// Real deployments are separate apps with their own .env. The client picks the
// Host, and .env.b says APP_ENV=local (the browser tests' clock), so .env.b must
// never sit next to a non-local .env.
if (($_SERVER['HTTP_HOST'] ?? null) === 'test-relying-party-b.test') {
    $app->loadEnvironmentFrom('.env.b');
}

return $app;

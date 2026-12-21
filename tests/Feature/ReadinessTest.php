<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Oidc\PremadeSigningKeys;
use Tests\TestCase;

/**
 * GET /ready, for a load balancer to send traffic only to a node whose
 * database, cache and signing key work (/up says only that PHP answers).
 * Lanyard's readiness check answers it, without a session or a throttle.
 */
class ReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_answers_200_with_each_check_and_starts_no_session(): void
    {
        PremadeSigningKeys::install();
        Artisan::call('lanyard:sweep');

        $response = $this->get('/ready')->assertOk()->assertExactJson([
            'status' => 'ready',
            'checks' => ['database' => 'ok', 'cache' => 'ok', 'signing_key' => 'ok', 'scheduler' => 'ok'],
        ]);

        $this->assertSame([], $response->headers->getCookies());
        $router = app(Router::class);
        $this->assertSame([], $router->gatherRouteMiddleware($router->getRoutes()->getByName('ready')), 'No route middleware: no session, no throttle');
    }

    public function test_it_answers_503_without_a_signing_key(): void
    {
        Artisan::call('lanyard:sweep');

        $this->get('/ready')->assertServiceUnavailable()->assertExactJson([
            'status' => 'not_ready',
            'checks' => ['database' => 'ok', 'cache' => 'ok', 'signing_key' => 'failing', 'scheduler' => 'ok'],
        ]);
    }
}

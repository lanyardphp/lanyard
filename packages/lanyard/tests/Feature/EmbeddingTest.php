<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Http\Middleware\RefuseCookielessCrossSiteRequests;
use Lanyard\Signing\SigningKeys;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/** Lanyard installed into a host app it knows nothing about. */
final class EmbeddingTest extends TestCase
{
    public function test_a_guest_at_authorize_goes_wherever_the_host_sends_guests(): void
    {
        app(SigningKeys::class)->rotate();
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));

        $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => 'https://app.example/callback',
            'scope' => 'openid',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect(FakeHost::LOGIN_PATH);

        $this->assertFalse(Route::has('login'), 'The host app has no route named login.');
    }

    public function test_its_settings_never_come_from_the_env_names_a_hosts_own_openid_sign_in_reads(): void
    {
        $hostsOwn = ['OIDC_ISSUER' => 'https://login.corp.example', 'OIDC_SECRETS' => 'corp:'.base64_encode(str_repeat('c', 32)),
            'OIDC_CA_BUNDLE' => '/etc/corp-ca.pem', 'OIDC_RETIRED_KEY_RETENTION_HOURS' => '1'];
        $defaults = require __DIR__.'/../../config/lanyard.php';

        try {
            $_SERVER = [...$_SERVER, ...$hostsOwn];
            $withTheHostsOwn = require __DIR__.'/../../config/lanyard.php';
        } finally {
            $_SERVER = array_diff_key($_SERVER, $hostsOwn);
        }

        $this->assertSame($defaults, $withTheHostsOwn);
    }

    public function test_the_schedule_sweeps_every_minute_and_prunes_purges_and_rotates_on_one_server(): void
    {
        $events = $this->lanyardEvents();

        $this->assertSame([
            'lanyard:sweep' => ['* * * * *', true, true],
            'lanyard:prune' => ['0 * * * *', false, true],
            'lanyard:purge --expired' => ['0 * * * *', false, true],
            'lanyard:keys:rotate --unless-too-soon' => ['0 0 1 * *', false, true],
        ], $events->map(fn (Event $event) => [$event->expression, $event->withoutOverlapping, $event->onOneServer])->all());
        $this->assertSame(10, $events['lanyard:sweep']->expiresAt, 'A lost overlap lock runs out after 10 minutes.');
    }

    #[DefineEnvironment('optedOut')]
    public function test_a_host_can_schedule_the_commands_itself(): void
    {
        $this->assertSame([], $this->lanyardEvents()->all());
    }

    public function test_cookieless_cross_site_requests_are_refused_before_the_hosts_session_starts(): void
    {
        $this->assertSame(RefuseCookielessCrossSiteRequests::class, app(HttpKernel::class)->getMiddlewareGroups()['web'][0]);

        $this->post('/host/callback', headers: ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();

        config(['lanyard.cross_site_refusal.except' => ['host/callback']]);
        $this->post('/host/callback', headers: ['Sec-Fetch-Site' => 'cross-site'])->assertOk();
    }

    public function test_the_hosts_own_pages_may_still_be_loaded_framed_or_fetched_by_other_sites(): void
    {
        $requests = [
            'an image' => ['Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'image'],
            'a frame' => ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'iframe'],
            'a fetch' => ['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'],
            'a link followed' => ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'],
        ];

        foreach ($requests as $request => $headers) {
            $this->assertSame(200, $this->get('/host/avatar', ['Sec-Fetch-Site' => 'cross-site', ...$headers])->getStatusCode(), $request);
        }

        $this->post('/host/callback', headers: ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'])->assertForbidden();
    }

    #[DefineEnvironment('optedOut')]
    public function test_a_host_can_place_the_cross_site_refusal_itself(): void
    {
        $this->assertNotContains(RefuseCookielessCrossSiteRequests::class, app(HttpKernel::class)->getMiddlewareGroups()['web']);
        $this->post('/host/callback', headers: ['Sec-Fetch-Site' => 'cross-site'])->assertOk();
    }

    /** @param  Router  $router */
    protected function defineRoutes($router): void
    {
        $router->middleware('web')->post('/host/callback', fn () => 'the host took it');
        $router->middleware('web')->get('/host/avatar', fn () => 'an image');
    }

    protected function optedOut(Application $app): void
    {
        $app['config']->set(['lanyard.schedule' => false, 'lanyard.cross_site_refusal.enabled' => false]);
    }

    /** @return Collection<string, Event> Lanyard's scheduled commands, by command line */
    private function lanyardEvents(): Collection
    {
        return collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'lanyard:'))
            ->keyBy(fn (Event $event) => (string) preg_replace('/^.*\s(lanyard:.*)$/', '$1', (string) $event->command));
    }
}

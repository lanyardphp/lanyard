<?php

namespace Tests\Feature\Oidc;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Behind a proxy that appends the address it saw to the X-Forwarded-For a
 * visitor sent, TRUSTED_PROXIES=* counts the visitor under whatever they
 * wrote first, so no per-address limit ever fills. The starter refuses * unless
 * APP_ENV is local; naming the proxy counts the address it saw.
 */
class TrustedProxiesTest extends OidcTestCase
{
    protected function tearDown(): void
    {
        TrustProxies::flushState();
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        parent::tearDown();
    }

    public function test_every_hop_is_trusted_only_in_local_development()
    {
        foreach (['production', 'staging', 'testing'] as $env) {
            $this->app['env'] = $env;

            try {
                $this->trusting('*');
                $this->fail("TRUSTED_PROXIES=* was taken with APP_ENV={$env}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('TRUSTED_PROXIES=*', $e->getMessage());
            }
        }

        $this->app['env'] = 'local';
        $this->trusting('*');
        $this->assertSame('198.51.100.1', $this->failedTokenRequest('198.51.100.1')[1], 'Local development may still trust every hop.');
    }

    public function test_a_named_proxy_counts_the_address_it_saw_whatever_the_visitor_wrote()
    {
        $this->app['env'] = 'production';
        $this->trusting(' 10.0.0.5 , 10.0.0.6');

        $statuses = [];
        $addresses = [];
        for ($i = 1; $i <= 25; $i++) {
            [$status, $address] = $this->failedTokenRequest("198.51.100.{$i}");
            $statuses[] = $status;
            $addresses[$address] = true;
        }

        $this->assertSame([400 => 20, 429 => 5], array_count_values($statuses));
        $this->assertSame(['203.0.113.9'], array_keys($addresses));
    }

    /** Boots the starter's own provider with this TRUSTED_PROXIES, as a deployment would. */
    private function trusting(string $value): void
    {
        TrustProxies::flushState();
        config(['app.trusted_proxies' => $value]);
        (new AppServiceProvider($this->app))->boot();
    }

    /**
     * One failed client authentication at the token endpoint, from the proxy
     * at 10.0.0.5, which appended the address it saw (203.0.113.9) to what
     * the visitor wrote.
     *
     * @return array{int, string|null}
     */
    private function failedTokenRequest(string $visitorWrote): array
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->withHeaders(['X-Forwarded-For' => "{$visitorWrote}, 203.0.113.9"])
            ->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $this->client->id,
                'client_secret' => 'not-the-secret-not-the-secret-not-the-secret-xx',
            ]);

        return [$response->getStatusCode(), $this->app['request']->ip()];
    }
}

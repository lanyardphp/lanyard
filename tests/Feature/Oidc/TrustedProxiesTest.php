<?php

namespace Tests\Feature\Oidc;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Behind a proxy that appends the address it saw to the X-Forwarded-For a
 * visitor sent, TRUSTED_PROXIES=* counts the visitor under whatever they
 * wrote first, so no per-address limit ever fills. The starter refuses a
 * catch-all unless APP_ENV is local; naming the proxy, or REMOTE_ADDR behind
 * one, counts the address it saw.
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
            foreach (['*', '**', '0.0.0.0/0', '::/0', '10.0.0.5, 0.0.0.0/0', '10.0.0.0/8,::/0', '0.0.0.0/00', '0.0.0.0/+0', '0.0.0.0/-0', '0.0.0.0/0.0', '0.0.0.0/0e0', '0.0.0.0/ 0', '::0/0', '0::/0'] as $catchAll) {
                $this->app['env'] = $env;

                try {
                    $this->trusting($catchAll);
                    $this->fail("TRUSTED_PROXIES={$catchAll} was taken with APP_ENV={$env}.");
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('trusts every hop', $e->getMessage(), $catchAll);
                }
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

    /** Only the peer that connected is trusted: right behind one proxy hop that can't be gone around. */
    public function test_remote_addr_counts_the_address_the_one_proxy_saw()
    {
        $this->app['env'] = 'production';
        $this->trusting('REMOTE_ADDR');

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

    public function test_a_narrower_range_is_taken()
    {
        $this->app['env'] = 'production';
        $this->trusting('10.0.0.0/8');

        $this->assertSame('203.0.113.9', $this->failedTokenRequest('198.51.100.1')[1]);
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

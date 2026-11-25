<?php

namespace Lanyard\Connect\Tests\Unit;

use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\Profile;
use Lanyard\Connect\Providers;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ProviderTest extends TestCase
{
    /** Under Octane each request runs in a copy of the app, with a config of its own. */
    #[Test]
    public function the_default_client_comes_from_the_container_asked_for_it(): void
    {
        config(['lanyard-connect.providers.default' => ['issuer' => 'https://idp.example', 'client_id' => 'the-apps', 'client_secret' => 's']]);
        $copy = clone $this->app;
        $copy->instance('config', clone $this->app['config']);
        $copy['config']->set('lanyard-connect.providers.default.client_id', 'the-copys');

        $this->assertSame('the-copys', $copy->make(OidcClient::class)->clientId());
    }

    #[Test]
    public function a_provider_needs_only_an_issuer_and_a_client(): void
    {
        config(['lanyard-connect.providers.default' => ['issuer' => 'https://idp.example', 'client_id' => 'a', 'client_secret' => 's']]);

        $provider = app(Providers::class)->named();

        $this->assertSame(Profile::Standard, $provider->profile);
        $this->assertSame(['openid', 'email', 'profile'], $provider->scopes);
        $this->assertSame([30, 600, 3600], [$provider->leeway, $provider->maxTokenAge, $provider->cacheTtl]);
        $this->assertTrue($provider->requiresLogoutTokenExp());
    }

    #[Test]
    public function outside_local_and_testing_an_issuer_that_isnt_https_is_refused(): void
    {
        config(['lanyard-connect.providers.default' => ['issuer' => 'http://idp.example', 'client_id' => 'a', 'client_secret' => 's']]);
        $this->assertSame('http://idp.example', app(Providers::class)->named()->issuer, 'Testing takes an http issuer.');
        $this->app?->detectEnvironment(fn () => 'local');
        $this->assertSame('http://idp.example', app(Providers::class)->named()->issuer, 'Local takes an http issuer.');

        $this->app?->detectEnvironment(fn () => 'production');

        $this->expectException(ConnectMisconfigured::class);
        $this->expectExceptionMessage("The Lanyard Connect provider [default] has an issuer that isn't https. Outside the local and testing environments codes and tokens only go over https: set 'providers.default.issuer' in config/lanyard-connect.php (OIDC_ISSUER for the default provider) to the provider's https URL.");

        app(Providers::class)->named();
    }

    /** @param  array<string, mixed>  $config */
    #[Test]
    #[DataProvider('misconfigurations')]
    public function it_says_what_to_change_when_the_config_is_wrong(?string $name, array $config, string $message): void
    {
        config(['lanyard-connect.providers.default' => $config]);

        $this->expectException(ConnectMisconfigured::class);
        $this->expectExceptionMessage($message);

        app(Providers::class)->named($name);
    }

    /** @return array<string, array{string|null, array<string, mixed>, string}> */
    public static function misconfigurations(): array
    {
        $complete = ['issuer' => 'https://idp.example', 'client_id' => 'a', 'client_secret' => 's'];

        return [
            'an unknown provider' => ['nope', $complete, "Lanyard Connect has no provider named [nope]. Add it under 'providers' in config/lanyard-connect.php, or name one that is there."],
            'no client secret' => [null, [...$complete, 'client_secret' => null], "The Lanyard Connect provider [default] needs an issuer, a client_id and a client_secret. Set them under 'providers.default' in config/lanyard-connect.php (the default provider reads OIDC_ISSUER, OIDC_CLIENT_ID and OIDC_CLIENT_SECRET)."],
            'an unknown profile' => [null, [...$complete, 'profile' => 'lenient'], "The Lanyard Connect provider [default] has the profile [lenient]. Set 'providers.default.profile' in config/lanyard-connect.php to standard (any OpenID provider) or lanyard (a Lanyard IdP)."],
        ];
    }
}

<?php

namespace Lanyard\Connect\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Lanyard\Connect\Directory;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A provider that can't be reached, or answers with an error: a page or an
 * answer that says so, never a 500, and nothing waits on it again for a
 * while, however many requests come in (the back-channel route is open to
 * anyone).
 */
class ProviderDownTest extends TestCase
{
    /** @param  Closure(FakeIdp): void  $outage */
    #[Test]
    #[DataProvider('outages')]
    public function signing_in_explains_on_a_page_that_the_provider_cant_be_reached(Closure $outage): void
    {
        $idp = new FakeIdp;
        $outage($idp);

        $this->get('/login')->assertStatus(502)->assertSee('Sign in is unavailable')->assertSee('The identity provider can’t be reached.');
        $this->get('/login')->assertStatus(502);
        Http::assertSentCount(1);

        $this->travel(16)->seconds();
        $idp->comeBack();

        $this->authorizeQuery($this->get('/login'));
    }

    /** @return array<string, array{Closure(FakeIdp): void}> */
    public static function outages(): array
    {
        return [
            'unreachable' => [fn (FakeIdp $idp) => $idp->becomeUnreachable()],
            'answering 503' => [fn (FakeIdp $idp) => $idp->answerEverythingWith(503)],
        ];
    }

    /** @param  Closure(FakeIdp): void  $outage */
    #[Test]
    #[DataProvider('outages')]
    public function a_directory_lookup_is_told_the_provider_cant_be_reached_for_a_client_token(Closure $outage): void
    {
        $idp = new FakeIdp(config: ['profile' => 'lanyard', 'directory' => ['path' => '/api/people', 'cache_ttl' => 60]]);
        app(OidcClients::class)->for()->discovery();
        $outage($idp);

        $this->expectException(ProviderUnreachable::class);

        app(Directory::class)->people(['sub-bob']);
    }

    #[Test]
    public function signing_out_still_signs_out_here_and_says_the_provider_couldnt_be_told(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp);
        Cache::flush();
        $idp->becomeUnreachable();

        $this->post('/logout')->assertRedirect(url('/'))
            ->assertSessionHas('error', 'You are signed out here, but the identity provider can’t be reached to sign you out there.');

        $this->assertGuest();
    }

    #[Test]
    public function a_logout_token_is_answered_at_once_with_a_503_so_the_provider_sends_it_again(): void
    {
        $idp = new FakeIdp;
        $token = $idp->logoutToken();
        $idp->becomeUnreachable();

        foreach (range(1, 3) as $attempt) {
            $this->postLogoutToken($token)->assertStatus(503)
                ->assertExactJson(['error' => 'temporarily_unavailable', 'error_description' => 'The identity provider can’t be reached.']);
        }

        Http::assertSentCount(1);
    }

    #[Test]
    public function a_key_refresh_that_fails_keeps_the_keys_it_had(): void
    {
        $idp = new FakeIdp;
        $this->postLogoutToken($idp->logoutToken())->assertOk();
        $idp->becomeUnreachable();

        $this->postLogoutToken($idp->logoutToken(header: ['kid' => 'unknown']))->assertStatus(503);

        $this->postLogoutToken($idp->logoutToken())->assertOk();
    }
}

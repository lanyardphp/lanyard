<?php

namespace Tests\Feature\Oidc;

use Lanyard\Clients\Clients;
use Lanyard\Consent\Consents;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;

/**
 * The consent page in this app's look (config/lanyard.php, views.consent),
 * its answer only with this session's CSRF token, and neither framed by
 * anyone. Every path through consent is in lanyard/lanyard's ConsentTest.
 */
class ConsentTest extends OidcTestCase
{
    public function test_a_third_party_gets_the_page_in_this_apps_look_and_approving_gives_a_code(): void
    {
        $client = $this->thirdParty();
        $url = $this->authorizeUrl(client: $client);

        $page = $this->signedIn()->get($url);

        $page->assertOk()
            ->assertViewIs('oidc.consent')
            ->assertSee('<h1>Allow App T?</h1>', false)
            ->assertSeeText('App T wants to sign you in with your '.config('app.name').' account. It will be able to:')
            ->assertSeeText('See your email address')
            ->assertSeeText('t.test')
            ->assertSee('<form method="post" action="'.route('lanyard.consent').'" class="actions">', false)
            ->assertSee('<input type="hidden" name="_token" value="'.session()->token().'" autocomplete="off">', false)
            ->assertSee('<input type="hidden" name="client_id" value="'.$client->id.'">', false)
            ->assertSee('<button type="submit" name="decision" value="approve">Allow</button>', false);
        $this->assertSame(0, AuthCode::query()->count());

        $back = $this->post(route('lanyard.consent'), ['_token' => session()->token(), ...$this->queryOf($url), 'decision' => 'approve']);

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get((string) $back->assertStatus(303)->headers->get('Location')), $client));
    }

    public function test_a_first_party_public_app_on_this_device_gets_continue_in_this_apps_look(): void
    {
        $client = $this->makeClient('Desk', 'http://desk.test');
        $client->forceFill(['secret' => null, 'redirect_uris' => ['http://127.0.0.1/callback']])->save();

        $this->signedIn()->get($this->authorizeUrl(['redirect_uri' => 'http://127.0.0.1:9000/callback'], $client))
            ->assertOk()
            ->assertViewIs('oidc.consent')
            ->assertSee('<h1>Continue to Desk?</h1>', false)
            ->assertSeeText('This app runs on your device');
    }

    public function test_only_the_answer_with_this_sessions_token_counts(): void
    {
        $client = $this->thirdParty();
        $url = $this->authorizeUrl(client: $client);
        $this->signedIn()->get($url)->assertOk();
        $parameters = [...$this->queryOf($url), 'decision' => 'approve'];
        $this->checkingCsrfTokens();

        $this->post(route('lanyard.consent'), $parameters)->assertStatus(419);
        $this->post(route('lanyard.consent'), ['_token' => 'not-this-sessions', ...$parameters])->assertStatus(419);
        $this->get($url)->assertOk()->assertViewIs('oidc.consent');
        $this->assertSame([], app(Consents::class)->remembered((string) $this->user->id, $client, null));

        $this->post(route('lanyard.consent'), ['_token' => session()->token(), ...$parameters])->assertStatus(303);
    }

    public function test_neither_the_page_nor_its_answer_may_be_framed(): void
    {
        $url = $this->authorizeUrl(client: $this->thirdParty());

        foreach ([
            'the page' => $this->signedIn()->get($url),
            'the answer' => $this->post(route('lanyard.consent'), ['_token' => session()->token(), ...$this->queryOf($url), 'decision' => 'deny']),
        ] as $what => $response) {
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), $what);
            $this->assertContains("frame-ancestors 'none'", $response->headers->all('Content-Security-Policy'), $what);
        }
    }

    private function thirdParty(): Client
    {
        $client = $this->makeClient('App T', 'http://t.test');
        app(Clients::class)->setFirstParty($client, false);

        return $client;
    }

    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }
}

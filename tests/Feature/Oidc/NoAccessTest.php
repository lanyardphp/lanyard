<?php

namespace Tests\Feature\Oidc;

use Lanyard\Access\ClientAccess;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Models\AuthCode;

/** Someone this app's IdP doesn't let use an app gets this app's own page for it (config/lanyard.php, views.no_access). */
class NoAccessTest extends OidcTestCase
{
    public function test_someone_without_access_gets_the_page_in_this_apps_look_with_the_way_back_to_the_app(): void
    {
        $client = $this->makeClient('App B', 'http://b.test', access: ClientAccess::Assigned);

        $response = $this->signedIn()->get($this->authorizeUrl(client: $client));

        $response->assertForbidden()
            ->assertViewIs('oidc.no-access')
            ->assertSeeText('You can’t use App B')
            ->assertSeeText('Back to App B')
            ->assertSee('href="'.e('http://b.test/callback?'.http_build_query([
                'error' => 'access_denied',
                'error_description' => 'The signed-in person may not use this app.',
                'state' => 'the-state',
                'iss' => 'https://idp.example',
            ])).'"', false);
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_an_app_that_takes_requests_offers_the_form_in_this_apps_look_and_then_says_the_request_is_pending(): void
    {
        $client = $this->makeClient('App B', 'http://b.test', access: ClientAccess::Assigned, requestable: true);
        $url = $this->authorizeUrl(client: $client);

        $this->signedIn()->get($url)
            ->assertForbidden()
            ->assertViewIs('oidc.no-access')
            ->assertSee('<form method="post" action="'.route('lanyard.access-requests').'">', false)
            ->assertSee('<input type="hidden" name="_token" value="'.session()->token().'" autocomplete="off">', false)
            ->assertSee('<input type="hidden" name="client_id" value="'.$client->id.'">', false)
            ->assertSee('<input type="hidden" name="nonce" value="the-nonce">', false)
            ->assertSeeText('Ask for access')
            ->assertSeeText('Back to App B');

        $back = $this->post(route('lanyard.access-requests'), ['_token' => session()->token(), ...$this->queryOf($url), 'reason' => 'I look after the books']);

        $back->assertStatus(303);
        $this->assertSame($this->queryOf($url), $this->queryOf((string) $back->headers->get('Location')));
        $this->assertSame([(string) $this->user->id, $client->id, 'I look after the books'], array_values(AccessRequest::query()->sole()->only('user_id', 'client_id', 'reason')));
        $this->get((string) $back->headers->get('Location'))
            ->assertForbidden()
            ->assertViewIs('oidc.no-access')
            ->assertSeeText('Request pending')
            ->assertSeeText('Back to App B')
            ->assertDontSee('<form', false);
    }

    public function test_a_refused_reason_is_shown_by_its_field_with_what_was_typed(): void
    {
        $client = $this->makeClient('App B', 'http://b.test', access: ClientAccess::Assigned, requestable: true);
        $url = $this->authorizeUrl(client: $client);
        $this->signedIn()->get($url)->assertForbidden();

        $this->post(route('lanyard.access-requests'), ['_token' => session()->token(), ...$this->queryOf($url), 'reason' => "Two\nlines"])->assertStatus(303);

        $this->get($url)
            ->assertForbidden()
            ->assertSee('aria-invalid="true" aria-describedby="reason-error"', false)
            ->assertSeeText('A reason (reason) is text without control characters, such as a line break.')
            ->assertSee('value="'.e("Two\nlines").'"', false);
        $this->assertSame(0, AccessRequest::query()->count());
    }

    public function test_only_the_form_with_this_sessions_token_asks(): void
    {
        $client = $this->makeClient('App B', 'http://b.test', access: ClientAccess::Assigned, requestable: true);
        $url = $this->authorizeUrl(client: $client);
        $this->signedIn()->get($url)->assertForbidden();
        $this->checkingCsrfTokens();

        $this->post(route('lanyard.access-requests'), $this->queryOf($url))->assertStatus(419);
        $this->post(route('lanyard.access-requests'), ['_token' => 'not-this-sessions', ...$this->queryOf($url)])->assertStatus(419);
        $this->assertSame(0, AccessRequest::query()->count());

        $this->post(route('lanyard.access-requests'), ['_token' => session()->token(), ...$this->queryOf($url)])->assertStatus(303);
        $this->assertSame((string) $this->user->id, AccessRequest::query()->sole()->user_id);
    }

    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }
}

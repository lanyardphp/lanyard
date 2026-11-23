<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * prompt=login and max_age=0 count from when the request first arrived, and
 * any other max_age from then too when that's earlier than max_age ago. The
 * host's session remembers it until the person comes back from its step-up
 * page: never for a silent request, which can't come back, and never
 * without bound.
 */
final class ArrivalsTest extends TestCase
{
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
        $this->host()->signIn(User::fixture());
        $this->travel(1)->seconds();
    }

    /** A step-up answered after the request arrived, but longer than max_age ago, still meets it. */
    public function test_a_step_up_slower_than_max_age_counts_from_when_the_request_first_arrived(): void
    {
        $this->travel(2)->minutes();
        $this->authorize(['max_age' => '60'])->assertRedirect(FakeHost::STEP_UP_PATH);
        $this->travel(1)->seconds();
        $this->host()->raise('low');
        $this->travel(62)->seconds();

        $this->authorize(['max_age' => '60'])->assertRedirectContains('code=');
    }

    /** A max_age beside it doesn't stretch prompt=login back to a verification made before the request. */
    public function test_prompt_login_with_a_max_age_still_asks_for_a_new_verification(): void
    {
        $this->travel(10)->seconds();

        $this->authorize(['prompt' => 'login', 'max_age' => '3600'])->assertRedirect(FakeHost::STEP_UP_PATH);
    }

    public function test_silent_requests_that_need_a_fresh_sign_in_leave_no_arrival_behind(): void
    {
        foreach (range(1, 20) as $attempt) {
            $this->authorize(['prompt' => 'none', 'max_age' => '0', 'state' => "attempt-{$attempt}"])
                ->assertRedirectContains('error=login_required');
        }

        $this->assertSame([], session('lanyard.arrived', []));
    }

    public function test_abandoned_requests_to_sign_in_again_are_remembered_ten_at_most_for_ten_minutes(): void
    {
        foreach (range(1, 15) as $attempt) {
            $this->authorize(['prompt' => 'login', 'state' => "attempt-{$attempt}"])->assertRedirect(FakeHost::STEP_UP_PATH);
        }

        $this->assertCount(10, session('lanyard.arrived'));

        $this->travel(11)->minutes();
        $this->authorize(['max_age' => '0', 'state' => 'later'])->assertRedirect(FakeHost::STEP_UP_PATH);

        $this->assertCount(1, session('lanyard.arrived'));
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function authorize(array $parameters): TestResponse
    {
        return $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'code_challenge' => Base64Url::encode(hash('sha256', 'a-verifier', true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]));
    }
}

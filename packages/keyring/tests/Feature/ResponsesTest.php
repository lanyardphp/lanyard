<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Keyring\Contracts\Responses\StatusResponse;
use Keyring\Contracts\SessionRegistry;
use Keyring\Enums\Assurance;
use Keyring\Facades\Keyring;
use Keyring\Factors\EmailCode;
use Keyring\Factors\Password;
use Keyring\Factors\Totp;
use Keyring\Factors\WebAuthn;
use Keyring\Features;
use Keyring\Notifications\VerificationCode;
use Lanyard\Http\Continuation;
use Lanyard\Keyring\Tests\Fixtures\SetsKeyringsListsItself;
use Lanyard\Keyring\Tests\Fixtures\UpdatePassword;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\Models\Client;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keyring's answers where an authorize request meets them: someone sent to
 * add a second factor or to choose a new password carries on to it once
 * they have, a prompt=none request gets its error instead of the page, and
 * a dead session carries on as a guest.
 */
final class ResponsesTest extends TestCase
{
    use SignsIn;

    /** What a browser sends with a page it navigates to: Keyring keeps only those to carry on to. */
    private const array NAVIGATION = ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

    private Client $client;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->push('keyring.features', Features::manageAuthenticators());
    }

    protected function setUp(): void
    {
        parent::setUp();

        Keyring::factors([Password::class, Totp::class, WebAuthn::securityKeys()->requireAttestation()]);
        Keyring::updateUserPasswordsUsing(UpdatePassword::class);

        // Everyone needs a second factor, as in the starter app.
        $this->app->make(Kernel::class)->appendMiddlewareToGroup('web', 'keyring.enrolled');

        $this->client = $this->registerApp('app');
    }

    public function test_adding_a_second_factor_carries_on_with_the_authorize_request(): void
    {
        $url = $this->authorizeUrl($this->client);

        $this->signedInWithPasswordOnly()->get($url, self::NAVIGATION)->assertRedirect('/settings/security')->assertSessionHas('status', 'enroll-first');

        $continue = $this->addAuthenticatorApp()->assertOk()->json('continue');

        $this->assertSame($url, $continue);
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($continue)));
    }

    public function test_prompt_none_never_shows_the_add_a_second_factor_page_and_isnt_carried_on_to(): void
    {
        $query = $this->redirectQuery($this->signedInWithPasswordOnly()->get($this->authorizeUrl($this->client, ['prompt' => 'none']), self::NAVIGATION));

        $this->assertSame('interaction_required', $query['error']);
        $this->assertSame('the-state', $query['state']);
        $this->addAuthenticatorApp()->assertOk()->assertJsonMissingPath('continue');
    }

    public function test_a_prompt_none_request_leaves_the_page_kept_before_it(): void
    {
        $url = $this->authorizeUrl($this->client);
        $this->signedInWithPasswordOnly()->get($url, self::NAVIGATION)->assertRedirect('/settings/security');

        $silent = $this->redirectQuery($this->get($this->authorizeUrl($this->client, ['prompt' => 'none', 'state' => 'silent']), self::NAVIGATION));

        $this->assertSame('interaction_required', $silent['error']);
        $this->assertSame($url, $this->addAuthenticatorApp()->assertOk()->json('continue'));
    }

    public function test_an_emailed_code_meets_no_requirement_so_the_request_waits_for_a_second_factor(): void
    {
        Keyring::factors([Password::class, Totp::class, EmailCode::asExtraStep()]);
        Notification::fake();
        $url = $this->authorizeUrl($this->client);
        $this->signedInWithPasswordOnly()->get($url, self::NAVIGATION)->assertRedirect('/settings/security');

        $this->postJson(route('keyring.authenticators.store', 'email-code'))->assertOk();
        $code = Notification::sent($this->app['auth']->user(), VerificationCode::class)->sole()->code;

        $this->postJson(route('keyring.authenticators.confirm', 'email-code'), ['code' => $code])->assertOk()->assertJsonMissingPath('continue');
        $this->assertSame($url, $this->addAuthenticatorApp()->assertOk()->json('continue'));
    }

    public function test_choosing_a_new_password_carries_on_with_the_authorize_request(): void
    {
        $user = User::fixture();
        Keyring::requirePasswordChange($user, 'Asked for by a test.');
        $url = $this->authorizeUrl($this->client);

        $this->signedInWithPasswordAndKey($user)->get($url, self::NAVIGATION)->assertRedirect('/settings/security')->assertSessionHas('status', 'change-password');

        $this->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertRedirect($url);

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($url)));
    }

    public function test_prompt_none_never_shows_the_password_change_page_and_isnt_carried_on_to(): void
    {
        $user = User::fixture();
        Keyring::requirePasswordChange($user, 'Asked for by a test.');

        $query = $this->redirectQuery($this->signedInWithPasswordAndKey($user)->get($this->authorizeUrl($this->client, ['prompt' => 'none']), self::NAVIGATION));

        $this->assertSame('interaction_required', $query['error']);
        $this->putJson(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-long-passphrase',
            'password_confirmation' => 'a-new-long-passphrase',
        ])->assertOk()->assertJsonPath('status', 'password-updated')->assertJsonMissingPath('redirect');
    }

    /**
     * A host that lets someone go on without a second factor answers
     * "second-factor-skipped" with Keyring's detour as "continue": an
     * invitation Lanyard kept for the guest wins over it, once, as it does
     * once a method is added.
     */
    public function test_going_on_without_a_second_factor_carries_on_to_an_invitation_kept_for_the_guest(): void
    {
        $session = $this->app['session']->driver();
        $invitation = Request::create('http://localhost/oidc/invitations/continue?signature=x');
        $invitation->setLaravelSession($session);
        Continuation::remember($invitation);
        $skip = Request::create('/settings/security/skip-second-factor', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $skip->setLaravelSession($session);
        $answer = fn () => TestResponse::fromBaseResponse(Keyring::response(StatusResponse::class, status: 'second-factor-skipped', data: ['continue' => 'http://localhost/dashboard'])->toResponse($skip));

        $this->assertSame($invitation->fullUrl(), $answer()->json('continue'));
        $this->assertSame('http://localhost/dashboard', $answer()->json('continue'));
    }

    public function test_a_dead_session_carries_on_with_the_authorize_request_as_a_guest(): void
    {
        $url = $this->authorizeUrl($this->client);
        $this->inABrowserOf(User::fixture())->signInTo($this->client);
        app(SessionRegistry::class)->revoke($this->currentSession()->id);

        $this->get($url)->assertRedirect($url)->assertHeader('Clear-Site-Data', '"cache", "storage"');
        $this->assertGuest();

        $this->get($url)->assertRedirect(route('login'));
        $this->assertSame($url, session('url.intended'));
    }

    public function test_a_silent_request_on_a_dead_session_gets_login_required(): void
    {
        $this->assertASilentRequestOnADeadSessionGetsLoginRequired();
    }

    /** Lanyard's guest route outlives an app whose own provider, booting after the packages', sets Keyring's list. */
    #[DefineEnvironment('appSettingKeyringsListsItself')]
    public function test_a_silent_request_on_a_dead_session_gets_login_required_when_the_app_sets_its_own_guest_routes(): void
    {
        $this->assertASilentRequestOnADeadSessionGetsLoginRequired();
    }

    /** Keyring ignores the whole list for one entry that isn't a non-empty string. */
    #[DefineEnvironment('appGuestRoutesFromAnEmptyEnvVariable')]
    public function test_a_silent_request_on_a_dead_session_gets_login_required_when_the_apps_guest_routes_hold_an_empty_entry(): void
    {
        $this->assertASilentRequestOnADeadSessionGetsLoginRequired();
    }

    protected function appSettingKeyringsListsItself(Application $app): void
    {
        $app->register(SetsKeyringsListsItself::class);
    }

    /** As explode(',', env('GUEST_ROUTES', '')) in an app's config/keyring.php gives it. */
    protected function appGuestRoutesFromAnEmptyEnvVariable(Application $app): void
    {
        $app->make(Repository::class)->set('keyring.sessions.continue_as_guest', ['']);
    }

    /**
     * Keyring signs the dead session out and asks for the request again as a
     * guest, so the client gets login_required, and nothing is saved for the
     * next sign in to come back to: that would get a code for a state the
     * client gave up on.
     */
    private function assertASilentRequestOnADeadSessionGetsLoginRequired(): void
    {
        $url = $this->authorizeUrl($this->client, ['prompt' => 'none']);
        $this->inABrowserOf(User::fixture())->signInTo($this->client);
        app(SessionRegistry::class)->revoke($this->currentSession()->id);

        $this->get($url)->assertRedirect($url);

        $this->assertSame('login_required', $this->redirectQuery($this->get($url))['error']);
        $this->assertNull(session('url.intended'));
    }

    private function signedInWithPasswordOnly(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs(User::withPasswordOnly())->withAssurance(Assurance::AAL1);
    }

    /** Verified just now with both, as changing the password asks. */
    private function signedInWithPasswordAndKey(User $user): static
    {
        return $this->inABrowserOf($user)->verifiedWith($user->authenticators()->sole());
    }

    /** @return TestResponse<Response> */
    private function addAuthenticatorApp(): TestResponse
    {
        $secret = $this->postJson(route('keyring.authenticators.store', 'totp'), ['password' => 'password'])->assertOk()->json('enrollment.secret');

        return $this->postJson(route('keyring.authenticators.confirm', 'totp'), ['code' => $this->totpCode($secret)]);
    }
}

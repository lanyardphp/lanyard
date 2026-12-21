<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DemoLocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Devices\HeaderLocator;
use Keyring\Models\Authenticator;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->withSecondFactor()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    /**
     * Some of the things to try depend on how the app was started.
     */
    public function test_the_dashboard_says_which_demo_settings_are_on()
    {
        $this->actingAs(User::factory()->withSecondFactor()->create());

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('demoSettings', [
                'locator' => null,
                'breachCheck' => ['signIns' => false, 'newPasswords' => false],
                'emailPreviews' => false,
            ]));

        config(['keyring.devices.locator' => DemoLocator::class, 'keyring.passwords.uncompromised' => true]);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('demoSettings.locator', 'demo')
            ->where('demoSettings.breachCheck', ['signIns' => true, 'newPasswords' => true]));

        config(['keyring.devices.locator' => HeaderLocator::class]);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('demoSettings.locator', 'cloudflare'));
    }

    /**
     * Your apps (Lanyard's launcher): the apps this account may open from
     * here, each linking to its initiate login URI with this IdP as iss, and
     * the apps it may ask to use, with its request's state. Asking from here
     * comes back here.
     */
    public function test_your_apps_lists_the_apps_to_open_and_those_to_ask_for_and_asking_comes_back_here()
    {
        config(['lanyard.issuer' => 'https://idp.example']);
        $user = User::factory()->withSecondFactor()->create();
        $wiki = $this->registerApp('Wiki', ClientAccess::Everyone, initiateLoginUri: 'https://wiki.test/auth/initiate-login');
        $this->registerApp('Mail', ClientAccess::Everyone);
        $payroll = $this->registerApp('Payroll', ClientAccess::Assigned, requestable: true);
        $this->registerApp('Hidden', ClientAccess::Assigned, initiateLoginUri: 'https://hidden.test/login');
        $this->actingAs($user);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('yourApps', [
                'open' => [['clientId' => $wiki->id, 'name' => 'Wiki', 'url' => 'https://wiki.test/auth/initiate-login?iss=https%3A%2F%2Fidp.example']],
                'requestable' => [['clientId' => $payroll->id, 'name' => 'Payroll', 'requestState' => null]],
            ]));

        $this->post(route('lanyard.access-requests'), ['client_id' => $payroll->id])
            ->assertStatus(303)
            ->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('yourApps.requestable', [['clientId' => $payroll->id, 'name' => 'Payroll', 'requestState' => 'pending']]));
    }

    /**
     * The launcher's session panel says when this session signed in, with
     * which factors and at what level, as Keyring counts them.
     */
    public function test_the_session_panel_says_when_and_how_this_session_signed_in()
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $totp = Authenticator::factory()->totp()->for($user, 'authenticatable')->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->post(route('keyring.login.verify', 'totp'), ['code' => $this->totpCode($totp)])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('session', [
                'signedInAt' => now()->toIso8601String(),
                'factors' => ['password', 'totp'],
                'assurance' => 'AAL2',
            ]));
    }

    /**
     * Each app's letter shows when its person last signed in there, from
     * the grant, so the apps they signed in to carry the app's ID.
     */
    public function test_connected_apps_carry_their_client_id_for_the_letters()
    {
        $user = User::factory()->withSecondFactor()->create();
        $wiki = $this->registerApp('Wiki', ClientAccess::Everyone, initiateLoginUri: 'https://wiki.test/auth/initiate-login');
        app(Subjects::class)->grant($wiki, $user);

        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('connectedApps.0.clientId', $wiki->id)
            ->where('connectedApps.0.name', 'Wiki'));
    }

    public function test_your_apps_is_empty_without_apps_to_open_or_ask_for()
    {
        $this->registerApp('Mail', ClientAccess::Everyone);
        $this->actingAs(User::factory()->withSecondFactor()->create());

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('yourApps', ['open' => [], 'requestable' => []]));
    }

    /**
     * Left unset, Keyring checks new passwords in production, but sign ins
     * are only checked when the setting says so.
     */
    public function test_the_breach_check_card_tells_new_passwords_from_sign_ins()
    {
        $this->actingAs(User::factory()->withSecondFactor()->create());
        $this->app['env'] = 'production';
        // Unset, as the app ships. Nothing here calls the API.
        config(['keyring.passwords.uncompromised' => null]);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('demoSettings.breachCheck', ['signIns' => false, 'newPasswords' => true]));

        config(['keyring.passwords.uncompromised' => false]);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('demoSettings.breachCheck', ['signIns' => false, 'newPasswords' => false]));
    }

    /**
     * Everyone needs a second factor (the keyring.enrolled middleware), so
     * until they have one every page sends them to where they add it.
     */
    public function test_users_without_a_second_factor_are_sent_to_add_one()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertRedirect(route('security.edit', absolute: false))
            ->assertSessionHas('status', 'enroll-first');

        $this->actingAs($user)->getJson(route('dashboard'))
            ->assertForbidden()
            ->assertJson(['status' => 'enroll-first', 'redirect' => '/settings/security']);
    }

    /**
     * An emailed code is a step at sign in, not a second factor, and
     * recovery codes are only a way back in.
     */
    public function test_an_emailed_code_is_not_the_second_factor_everyone_needs()
    {
        $user = User::factory()->create();
        Authenticator::factory()->emailCode()->for($user, 'authenticatable')->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertRedirect(route('security.edit', absolute: false));
    }

    private function registerApp(string $name, ClientAccess $access, bool $requestable = false, ?string $initiateLoginUri = null): Client
    {
        $host = strtolower($name).'.test';

        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$host}/auth/callback"],
            access: $access,
            requestable: $requestable,
            initiateLoginUri: $initiateLoginUri,
        ));
    }

    public function test_the_public_pages_stay_open_to_someone_who_still_has_to_add_one()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('home'))->assertOk();
        $this->actingAs($user)->get(route('well-known.passkeys'))->assertOk();
    }
}

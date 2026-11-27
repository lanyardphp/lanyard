<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Enums\Assurance;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Subjects\Subjects;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * One app in the console: its tabs, registering one, its settings and who
 * may use it, a new secret shown once, and retiring it. Each change names
 * the admin in the audit log, and each is checked against their role and
 * scope, setting by setting.
 */
class AppDetailTest extends OidcTestCase
{
    private User $owner;

    private Client $payroll;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00'));
        $this->owner = $this->activeAdmin(Role::Owner, RoleScope::everything());
        $this->payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
    }

    public function test_the_page_shows_the_app_with_what_its_tabs_need(): void
    {
        $finance = app(Groups::class)->create('finance', 'Finance', null);
        app(Assignments::class)->assignGroup($this->payroll, $finance->name, null, null);
        app(Assignments::class)->assignPerson($this->payroll, $this->user->email, CarbonImmutable::parse('2026-12-31 12:00:00'), null);
        app(Clients::class)->setMinimumAcr($this->payroll, 'aal2', (string) $this->owner->id);
        app(Streams::class)->setByOperator($this->payroll, Stream::POLL, null);

        $this->console()->get(route('admin.apps.show', $this->payroll->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/apps/show')
                ->where('tab', 'overview')
                ->where('app.name', 'Payroll')
                ->where('app.host', 'payroll.test')
                ->where('app.kind', 'Confidential')
                ->where('app.minimumLevel', 'aal2')
                ->where('app.redirectUris', ['https://payroll.test/callback'])
                ->where('app.backchannelLogoutUri', 'https://payroll.test/backchannel')
                ->where('app.minAcr', 'aal2')
                ->where('app.everyone', false)
                ->where('app.firstParty', true)
                ->where('levels', ['aal1', 'aal2', 'aal3'])
                ->where('who', [
                    'groups' => [['name' => 'Finance', 'until' => null, 'id' => $finance->id]],
                    'people' => [['name' => 'Alice Example', 'until' => '2026-12-31T12:00:00+00:00', 'id' => (string) $this->user->id, 'canRemove' => true]],
                ])
                ->where('stream', ['status' => 'Stream on', 'delivery' => 'Poll', 'endpointUrl' => null, 'events' => ['session-revoked', 'credential-change', 'assurance-level-change']])
                ->where('can', ['changeSettings' => true, 'manageAccess' => true, 'makeFirstParty' => true, 'rotateSecret' => true, 'retire' => true])
                ->where('activity', []));

        $this->console()->get(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'activity']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'activity')
                ->where('activity.0', ['at' => '2026-11-27T10:00:00+00:00', 'action' => 'Stream set', 'actor' => null])
                ->where('activity.1', ['at' => '2026-11-27T10:00:00+00:00', 'action' => 'App minimum set', 'actor' => $this->owner->name]));
    }

    public function test_an_app_nobody_registered_is_not_found(): void
    {
        $this->console()->get(route('admin.apps.show', 'no-such-app'))->assertNotFound();
    }

    public function test_registering_a_confidential_app_shows_its_secret_once_and_keeps_it_nowhere(): void
    {
        $response = $this->console()->withHeaders(['X-Inertia' => 'true'])->post(route('admin.apps.store'), [
            'name' => 'Billing',
            'public' => '0',
            'redirect_uris' => "https://billing.test/callback\r\nhttps://billing.test/other\n",
            'post_logout_redirect_uris' => 'https://billing.test/',
            'backchannel_logout_uri' => 'https://billing.test/backchannel',
            'third_party' => '1',
        ]);

        $billing = Client::query()->where('name', 'Billing')->sole();
        $response->assertOk()
            ->assertJsonPath('component', 'admin/apps/secret')
            ->assertJsonPath('url', "/admin/apps/{$billing->id}")
            ->assertJsonPath('encryptHistory', true)
            ->assertJsonPath('props.created', true)
            ->assertJsonPath('props.app', ['id' => $billing->id, 'name' => 'Billing']);
        $this->assertShownOnce($response, $billing);
        $this->assertSame(['https://billing.test/callback', 'https://billing.test/other'], $billing->redirect_uris);
        $this->assertSame(['https://billing.test/'], $billing->post_logout_redirect_uris);
        $this->assertFalse($billing->first_party);
        $this->assertSame(ClientAccess::Assigned, $billing->access);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_registered', 'client_id' => $billing->id, 'actor_id' => (string) $this->owner->id]);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_settings_changed', 'client_id' => $billing->id, 'actor_id' => (string) $this->owner->id]);
    }

    public function test_registering_a_public_app_shows_no_secret(): void
    {
        $this->console()->post(route('admin.apps.store'), [
            'name' => 'Phone app',
            'public' => '1',
            'redirect_uris' => 'http://127.0.0.1/callback',
        ])->assertRedirect(route('admin.apps.show', Client::query()->where('name', 'Phone app')->sole()->id));

        $phone = Client::query()->where('name', 'Phone app')->sole();
        $this->assertFalse($phone->confidential());
        $this->assertTrue($phone->first_party);
    }

    public function test_a_registration_refused_names_the_field_and_stores_nothing(): void
    {
        $this->console()->from(route('admin.apps.create'))->post(route('admin.apps.store'), [
            'name' => 'Billing',
            'public' => '0',
            'redirect_uris' => "https://billing.test/callback\nnot a url",
        ])->assertRedirect(route('admin.apps.create'))->assertSessionHasErrors('redirect_uris');

        $this->assertDatabaseMissing('lanyard_clients', ['name' => 'Billing']);
    }

    public function test_an_app_admin_changes_its_sign_in_settings_and_applies_its_minimum_now(): void
    {
        app(Subjects::class)->grant($this->payroll, $this->user);
        $admin = $this->activeAdmin(Role::AppAdmin, RoleScope::client($this->payroll->id));

        $this->actingAs($admin)->withAssurance(Assurance::AAL2)->patch(route('admin.apps.settings', $this->payroll->id), [
            'min_acr' => 'aal2',
            'apply_now' => '1',
            'initiate_login_uri' => 'https://payroll.test/login',
            'refresh_tokens' => '1',
            'third_party' => '0',
        ])->assertRedirect(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'sign-in']))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Saved, and 1 person signed out of Payroll.');

        $payroll = $this->payroll->fresh();
        $this->assertSame('aal2', $payroll->min_acr);
        $this->assertSame('https://payroll.test/login', $payroll->initiate_login_uri);
        $this->assertTrue($payroll->handlesGrant('refresh_token'));
        $this->assertTrue($payroll->first_party);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_minimum_set', 'client_id' => $payroll->id, 'actor_id' => (string) $admin->id]);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_settings_changed', 'client_id' => $payroll->id, 'actor_id' => (string) $admin->id]);
    }

    public function test_saving_the_sign_in_form_changes_only_what_the_admin_changed_there(): void
    {
        $loaded = ['min_acr' => '', 'initiate_login_uri' => '', 'refresh_tokens' => '0', 'third_party' => '0'];
        // After the form loaded, another admin turns refresh tokens on and someone gets one.
        app(Clients::class)->applySettings($this->client, ['refresh_tokens' => true]);
        $this->assertArrayHasKey('refresh_token', $this->signedIn()->exchange($this->codeFor())->assertOk()->json());
        $this->flushSession();

        $this->console()->patch(route('admin.apps.settings', $this->client->id), ['min_acr' => 'aal2', 'initiate_login_uri' => '', 'third_party' => '0', 'loaded' => $loaded])
            ->assertRedirect(route('admin.apps.show', ['client' => $this->client->id, 'tab' => 'sign-in']));

        $app = $this->client->fresh();
        $this->assertSame('aal2', $app->min_acr);
        $this->assertTrue($app->handlesGrant('refresh_token'));
        $this->assertTrue(RefreshToken::query()->where('client_id', $app->id)->where('revoked', false)->exists());
    }

    public function test_a_retired_app_refuses_changes_to_who_may_use_it_and_its_settings(): void
    {
        app(Clients::class)->retire($this->payroll);
        $audited = DB::table('lanyard_audit_events')->count();

        $this->console()->patch(route('admin.apps.access', $this->payroll->id), ['access' => 'everyone', 'requestable' => '1'])
            ->assertSessionHasErrors('client');
        $this->console()->patch(route('admin.apps.settings', $this->payroll->id), ['min_acr' => 'aal2', 'refresh_tokens' => '1'])
            ->assertSessionHasErrors('client');

        $payroll = $this->payroll->fresh();
        $this->assertSame(ClientAccess::Assigned, $payroll->access);
        $this->assertNull($payroll->min_acr);
        $this->assertFalse($payroll->handlesGrant('refresh_token'));
        $this->assertDatabaseCount('lanyard_audit_events', $audited);
    }

    public function test_an_app_admin_over_the_app_is_refused_making_it_first_or_third_party(): void
    {
        $admin = $this->activeAdmin(Role::AppAdmin, RoleScope::client($this->payroll->id));

        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->patch(route('admin.apps.settings', $this->payroll->id), ['min_acr' => 'aal2', 'third_party' => '1'])
            ->assertForbidden();

        $this->assertTrue($this->payroll->fresh()->first_party);
        $this->assertNull($this->payroll->fresh()->min_acr);
    }

    public function test_an_app_admin_over_the_app_is_refused_opening_it_to_everyone(): void
    {
        $admin = $this->activeAdmin(Role::AppAdmin, RoleScope::client($this->payroll->id));

        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->patch(route('admin.apps.access', $this->payroll->id), ['access' => 'everyone', 'requestable' => '0'])
            ->assertForbidden();

        $this->assertSame(ClientAccess::Assigned, $this->payroll->fresh()->access);
        $this->assertDatabaseMissing('lanyard_audit_events', ['action' => 'client_access_set']);
    }

    public function test_an_access_admin_over_the_app_changes_who_may_use_it(): void
    {
        $admin = $this->activeAdmin(Role::AccessAdmin, RoleScope::client($this->payroll->id));

        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->patch(route('admin.apps.access', $this->payroll->id), ['access' => 'everyone', 'requestable' => '1'])
            ->assertRedirect(route('admin.apps.show', ['client' => $this->payroll->id, 'tab' => 'access']));

        $this->assertSame(ClientAccess::Everyone, $this->payroll->fresh()->access);
        $this->assertTrue($this->payroll->fresh()->requestable);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_access_set', 'client_id' => $this->payroll->id, 'actor_id' => (string) $admin->id]);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_requestable_set', 'client_id' => $this->payroll->id, 'actor_id' => (string) $admin->id]);
    }

    public function test_a_new_secret_is_shown_once_and_kept_nowhere(): void
    {
        $response = $this->console()->withHeaders(['X-Inertia' => 'true'])
            ->post(route('admin.apps.secret', $this->payroll->id), ['keep_previous_for' => '24']);

        $response->assertOk()
            ->assertJsonPath('component', 'admin/apps/secret')
            ->assertJsonPath('url', "/admin/apps/{$this->payroll->id}")
            ->assertJsonPath('encryptHistory', true)
            ->assertJsonPath('props.created', false)
            ->assertJsonPath('props.previousSecretUntil', '2026-11-28T10:00:00+00:00');
        $this->assertShownOnce($response, $this->payroll->fresh());
        $this->assertTrue(app(Clients::class)->authenticates($this->payroll->fresh(), self::SECRET));
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_secret_rotated', 'client_id' => $this->payroll->id, 'actor_id' => (string) $this->owner->id]);

        $this->console()->post(route('admin.apps.secret', $this->payroll->id), ['keep_previous_for' => '0'])->assertOk();

        $this->assertFalse(app(Clients::class)->authenticates($this->payroll->fresh(), self::SECRET));
    }

    public function test_retiring_an_app_is_audited_and_happens_once(): void
    {
        $this->console()->post(route('admin.apps.retire', $this->payroll->id))
            ->assertRedirect(route('admin.apps.show', $this->payroll->id))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Payroll is retired.');

        $this->assertTrue($this->payroll->fresh()->revoked);
        $this->assertDatabaseHas('lanyard_audit_events', ['action' => 'client_retired', 'client_id' => $this->payroll->id, 'actor_id' => (string) $this->owner->id]);

        $this->console()->post(route('admin.apps.retire', $this->payroll->id))->assertSessionHasErrors('client');

        $this->console()->get(route('admin.apps.show', $this->payroll->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('app.retired', true)
                ->where('can', ['changeSettings' => false, 'manageAccess' => false, 'makeFirstParty' => false, 'rotateSecret' => false, 'retire' => false]));
    }

    public function test_an_app_admin_over_the_app_may_neither_retire_it_nor_see_the_buttons_for_what_they_may_not_do(): void
    {
        $admin = $this->activeAdmin(Role::AppAdmin, RoleScope::client($this->payroll->id));

        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->get(route('admin.apps.show', $this->payroll->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('can', ['changeSettings' => true, 'manageAccess' => false, 'makeFirstParty' => false, 'rotateSecret' => true, 'retire' => false]));
        $this->actingAs($admin)->withAssurance(Assurance::AAL2)
            ->post(route('admin.apps.retire', $this->payroll->id))
            ->assertForbidden();

        $this->assertFalse($this->payroll->fresh()->revoked);
    }

    /** The secret in the response works, the browser is told to store none of it, and the session holds none of it. */
    private function assertShownOnce(TestResponse $response, Client $client): void
    {
        $secret = (string) $response->json('props.secret');

        $this->assertTrue(app(Clients::class)->authenticates($client, $secret));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($secret, serialize(session()->all()));
    }

    private function console(): static
    {
        return $this->actingAs($this->owner)->withAssurance(Assurance::AAL2);
    }

    private function activeAdmin(Role $role, RoleScope $scope): User
    {
        $admin = User::factory()->withSecondFactor()->create();
        $roles = app(AdminRoles::class);
        $roles->grant((string) $admin->id, $role, $scope, null);
        $roles->activate((string) $admin->id, $role, $scope, 240, 'Looking after the console');

        return $admin;
    }
}

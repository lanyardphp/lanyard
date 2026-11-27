<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Keyring\Activity\SecurityLog;
use Keyring\Contracts\SessionRegistry;
use Keyring\Facades\Keyring;
use Keyring\Models\SecurityEvent;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Clients\Clients;
use Lanyard\Directory\Events\DirectoryCalled;
use Lanyard\Events\SignalReceived;
use Lanyard\Keyring\Listeners\RecordInSecurityLog;
use Lanyard\Keyring\Tests\Fixtures\SetsKeyringsListsItself;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\Lanyard;
use Lanyard\Signals\Effects;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/**
 * What Lanyard (and its directory) does is in Keyring's security log, by ID,
 * as the entries of the person they're about, which Keyring's activity list
 * leaves out (security_log.unlisted) and a force delete takes with the rest.
 */
final class SecurityLogTest extends TestCase
{
    use SignsIn;

    public function test_a_token_issued_is_logged_with_its_client_person_grant_and_session(): void
    {
        $client = $this->registerApp('app');
        $user = User::fixture();

        $this->inABrowserOf($user)->signInTo($client);

        $entry = SecurityEvent::query()->where('type', 'lanyard.token_issued')->sole();
        // In any key order: MySQL's JSON keeps its own.
        $this->assertEquals([
            'client_id' => $client->id,
            'grant_type' => 'authorization_code',
            'idp_session_id' => DB::table(Lanyard::table('sessions'))->value('id'),
        ], $entry->meta);
        $this->assertTrue($entry->authenticatable?->is($user));
    }

    public function test_a_logout_token_delivered_is_logged(): void
    {
        $client = $this->registerApp('app');
        $this->inABrowserOf(User::fixture())->signInTo($client);
        $idpSession = DB::table(Lanyard::table('sessions'))->value('id');

        app(SessionRegistry::class)->revoke($this->currentSession()->id);

        $this->assertEquals([
            'client_id' => $client->id,
            'idp_session_id' => $idpSession,
            'security_event_id' => DB::table(Lanyard::table('security_events'))->value('id'),
        ], SecurityEvent::query()->where('type', 'lanyard.logout_delivered')->sole()->meta);
    }

    public function test_a_logout_token_given_up_on_is_logged_as_a_warning_with_why(): void
    {
        $client = $this->registerApp('app');
        $this->inABrowserOf(User::fixture())->signInTo($client);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('Not this one', 400)]);

        app(SessionRegistry::class)->revoke($this->currentSession()->id);

        $entry = SecurityEvent::query()->where('type', 'lanyard.logout_failed')->sole();
        $this->assertSame('warning', $entry->severity->value);
        $this->assertSame($client->id, $entry->meta['client_id']);
        $this->assertStringContainsString('400', $entry->meta['error']);
    }

    public function test_a_reused_refresh_token_is_logged_as_a_warning_by_id_and_off_the_activity_list(): void
    {
        $client = $this->registerApp('app');
        app(Clients::class)->setRefreshTokens($client, true);
        $user = User::fixture();
        $refreshToken = $this->inABrowserOf($user)->redeem($client, $this->codeFor($client))->assertOk()->json('refresh_token');
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $client->id, 'client_secret' => $this->secretOf('app')];
        $this->post(route('lanyard.token'), $refresh)->assertOk();

        $this->post(route('lanyard.token'), $refresh)->assertBadRequest();

        $entry = SecurityEvent::query()->where('type', 'lanyard.refresh_token_reused')->sole();
        $this->assertSame('warning', $entry->severity->value);
        $this->assertEquals([
            'client_id' => $client->id,
            'chain_id' => DB::table(Lanyard::table('refresh_tokens'))->value('chain_id'),
            'idp_session_id' => DB::table(Lanyard::table('sessions'))->value('id'),
        ], $entry->meta);
        $this->assertTrue($entry->authenticatable?->is($user));
        $this->assertNotContains('lanyard.refresh_token_reused', Keyring::activity($user)->pluck('type')->all());
    }

    public function test_a_received_signal_is_logged_by_id_off_the_activity_list_as_a_warning_when_it_signed_the_person_out(): void
    {
        $user = User::fixture();

        Event::dispatch(new SignalReceived('https://app.example', 'client-1', Effects::CREDENTIAL_COMPROMISE, 'jti-1', (string) $user->getKey()));
        Event::dispatch(new SignalReceived('https://vendor.example', null, Effects::VERIFICATION, 'jti-2', null));

        $signedOut = SecurityEvent::query()->where('type', 'lanyard.signal_received')->where('meta->jti', 'jti-1')->sole();
        $this->assertEquals(['issuer' => 'https://app.example', 'client_id' => 'client-1', 'event_type' => Effects::CREDENTIAL_COMPROMISE, 'jti' => 'jti-1'], $signedOut->meta);
        $this->assertSame('warning', $signedOut->severity->value);
        $this->assertTrue($signedOut->authenticatable?->is($user));
        $this->assertNotContains('lanyard.signal_received', Keyring::activity($user)->pluck('type')->all());

        $acknowledged = SecurityEvent::query()->where('type', 'lanyard.signal_received')->where('meta->jti', 'jti-2')->sole();
        $this->assertSame('info', $acknowledged->severity->value);
        $this->assertNull($acknowledged->getAttribute('authenticatable_id'));
    }

    public function test_a_directory_call_is_logged_with_its_client_and_what_it_was_about(): void
    {
        Event::dispatch(new DirectoryCalled('client-1', 'Shop', 'invite', ['email' => 'ada@example.test', 'sent' => true]));

        $entry = SecurityEvent::query()->where('type', 'lanyard.directory.invite')->sole();
        $this->assertEquals(['client_id' => 'client-1', 'client' => 'Shop', 'email' => 'ada@example.test', 'sent' => true], $entry->meta);
        $this->assertSame('info', $entry->severity->value);
        $this->assertNull($entry->getAttribute('authenticatable_id'));
    }

    public function test_lanyards_entries_about_a_person_are_theirs_and_off_their_activity_list(): void
    {
        $user = User::fixture();
        $shop = $this->registerApp('shop');
        $forum = $this->registerApp('forum');
        Http::swap(new Factory);
        Http::fake(['https://forum.example/*' => Http::response('Not this one', 400), '*' => Http::response(status: 204)]);

        $this->inABrowserOf($user)->signInTo($shop);
        $this->signInTo($forum);
        Event::dispatch(new DirectoryCalled($shop->id, 'shop', 'invite', ['email' => $user->email, 'sent' => true], (string) $user->getKey()));
        app(SessionRegistry::class)->revoke($this->currentSession()->id);
        app(SecurityLog::class)->record('signed_out', $user);

        $entries = SecurityEvent::query()->whereIn('type', RecordInSecurityLog::TYPES)->get();
        $this->assertEqualsCanonicalizing(
            ['lanyard.token_issued', 'lanyard.token_issued', 'lanyard.directory.invite', 'lanyard.logout_delivered', 'lanyard.logout_failed'],
            $entries->pluck('type')->all(),
        );
        $this->assertTrue($entries->every(fn (SecurityEvent $entry) => $entry->authenticatable?->is($user) === true));
        $this->assertSame(['signed_out'], Keyring::activity($user)->pluck('type')->all());
    }

    public function test_changes_to_a_persons_access_are_theirs_by_id_and_off_their_activity_list(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $operator = (string) User::fixture('Op')->getKey();
        $client = $this->registerApp('app');
        app(Groups::class)->create('staff', null, $operator);
        app(SecurityLog::class)->record('signed_out', $ada);

        app(Members::class)->add('staff', $ada->email, '+1 hour', $operator);
        app(Members::class)->remove('staff', $ada->email, null);
        app(Assignments::class)->assignGroup($client, 'staff', null, $operator);
        app(Assignments::class)->assignPerson($client, $ada->email, null, $operator);
        app(Assignments::class)->unassignPerson($client, $ada->email, $operator);

        $staff = DB::table(Lanyard::table('groups'))->value('id');
        $entries = SecurityEvent::query()->where('type', 'like', 'lanyard.access.%')->orderBy('id')->get();
        $this->assertSame(['lanyard.access.member_added', 'lanyard.access.member_removed', 'lanyard.access.assigned', 'lanyard.access.unassigned'], $entries->pluck('type')->all());
        $this->assertEquals([
            ['group_id' => $staff, 'group' => 'staff', 'expires_at' => now()->addHour()->toIso8601ZuluString(), 'by' => $operator],
            ['group_id' => $staff, 'group' => 'staff', 'by' => null],
            ['client_id' => $client->id, 'expires_at' => null, 'by' => $operator],
            ['client_id' => $client->id, 'by' => $operator],
        ], $entries->pluck('meta')->all());
        $this->assertTrue($entries->every(fn (SecurityEvent $entry) => $entry->authenticatable?->is($ada) === true));
        $this->assertSame(4, SecurityEvent::query()->whereIn('type', RecordInSecurityLog::TYPES)->count());
        $this->assertSame(['signed_out'], Keyring::activity($ada)->pluck('type')->all());
    }

    public function test_asking_to_use_an_app_and_each_decision_are_the_askers_by_id_and_off_their_activity_list(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $adaId = (string) $ada->getKey();
        $approver = (string) User::fixture('Op')->getKey();
        $client = $this->registerApp('app');
        app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
        app(AccessRequests::class)->setRequestable($client, true, null);
        app(SecurityLog::class)->record('signed_out', $ada);

        $denied = app(AccessRequests::class)->request($adaId, $client->id, 'a reason that stays in the table');
        app(AccessRequests::class)->deny($denied->id, $approver, null);
        $approved = app(AccessRequests::class)->request($adaId, $client->id, null);
        app(AccessRequests::class)->approve($approved->id, $approver, '+1 hour');

        $entries = SecurityEvent::query()->where('type', 'like', 'lanyard.access.%')->orderBy('id')->get();
        $this->assertSame(['lanyard.access.requested', 'lanyard.access.request_denied', 'lanyard.access.requested', 'lanyard.access.request_approved', 'lanyard.access.assigned'], $entries->pluck('type')->all());
        $this->assertEquals([
            ['request_id' => $denied->id, 'client_id' => $client->id, 'by' => $adaId],
            ['request_id' => $denied->id, 'client_id' => $client->id, 'by' => $approver],
            ['request_id' => $approved->id, 'client_id' => $client->id, 'by' => $adaId],
            ['request_id' => $approved->id, 'client_id' => $client->id, 'expires_at' => now()->addHour()->toIso8601ZuluString(), 'by' => $approver],
            ['client_id' => $client->id, 'expires_at' => now()->addHour()->toIso8601ZuluString(), 'by' => $approver],
        ], $entries->pluck('meta')->all());
        $this->assertTrue($entries->every(fn (SecurityEvent $entry) => $entry->authenticatable?->is($ada) === true));
        $this->assertSame(5, SecurityEvent::query()->whereIn('type', RecordInSecurityLog::TYPES)->count());
        $this->assertSame(['signed_out'], Keyring::activity($ada)->pluck('type')->all());
    }

    public function test_a_new_end_for_a_persons_access_is_theirs_by_id_and_off_their_activity_list(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        $operator = (string) User::fixture('Op')->getKey();
        $client = $this->registerApp('app');
        app(Groups::class)->create('staff', null, null);
        app(Members::class)->add('staff', $ada->email, '+1 hour', null);
        app(Assignments::class)->assignPerson($client, $ada->email, '+1 hour', null);
        app(SecurityLog::class)->record('signed_out', $ada);

        app(Members::class)->setExpiry('staff', $ada->email, '+1 day', $operator);
        app(Assignments::class)->setPersonExpiry($client, $ada->email, null, $operator);

        $entries = SecurityEvent::query()->whereIn('type', ['lanyard.access.member_expiry_set', 'lanyard.access.assignment_expiry_set'])->orderBy('id')->get();
        $this->assertEquals([
            ['group_id' => DB::table(Lanyard::table('groups'))->value('id'), 'group' => 'staff', 'expires_at' => now()->addDay()->toIso8601ZuluString(), 'by' => $operator],
            ['client_id' => $client->id, 'expires_at' => null, 'by' => $operator],
        ], $entries->pluck('meta')->all());
        $this->assertTrue($entries->every(fn (SecurityEvent $entry) => $entry->authenticatable?->is($ada) === true));
        $this->assertSame(['signed_out'], Keyring::activity($ada)->pluck('type')->all());
    }

    public function test_a_force_delete_takes_lanyards_entries_about_the_person_with_it(): void
    {
        $user = User::fixture('Ada');
        $other = User::fixture('Grace');
        $client = $this->registerApp('app');
        $this->inABrowserOf($other)->signInTo($client);
        $this->inABrowserOf($user)->signInTo($client);

        $user->forceDelete();

        $this->assertTrue(SecurityEvent::query()->where('type', 'lanyard.token_issued')->sole()->authenticatable?->is($other));
        // The delete signed Ada out of the app once she was gone: the entry names nobody.
        $this->assertNull(SecurityEvent::query()->where('type', 'lanyard.logout_delivered')->sole()->getAttribute('authenticatable_id'));
    }

    /** Pushed, as Keyring's docs have a package add its types, so the app's own stay listed. */
    #[DefineEnvironment('unlistingATypeOfTheApps')]
    public function test_lanyards_types_are_unlisted_next_to_the_apps_own(): void
    {
        $this->assertSame(['acme.report_exported', ...RecordInSecurityLog::TYPES], Keyring::unlistedActivityTypes());
    }

    protected function unlistingATypeOfTheApps(Application $app): void
    {
        $app->make(Repository::class)->set('keyring.security_log.unlisted', ['acme.report_exported']);
    }

    /** Added again once every provider has booted, so an app's own provider that sets the list keeps them unlisted. */
    #[DefineEnvironment('appSettingKeyringsListsItself')]
    public function test_lanyards_types_stay_unlisted_when_the_apps_own_provider_sets_the_list(): void
    {
        $this->assertSame(['acme.report_exported', ...RecordInSecurityLog::TYPES], Keyring::unlistedActivityTypes());
    }

    protected function appSettingKeyringsListsItself(Application $app): void
    {
        $app->register(SetsKeyringsListsItself::class);
    }
}

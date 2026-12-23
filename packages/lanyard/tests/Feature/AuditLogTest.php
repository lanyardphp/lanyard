<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Agents\YourAgents;
use Lanyard\Audit\AuditEvent;
use Lanyard\Audit\AuditFilter;
use Lanyard\Audit\AuditLog;
use Lanyard\Audit\ExportFormat;
use Lanyard\Audit\RecordInAuditLog;
use Lanyard\Clients\Clients;
use Lanyard\Consent\Consents;
use Lanyard\Events\LogoutDelivered;
use Lanyard\Events\LogoutFailed;
use Lanyard\Events\PersonChanged;
use Lanyard\Events\SignalReceived;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use RuntimeException;

/**
 * The audit log (Lanyard\Audit\AuditLog): one row for each governance
 * change, app sign in, refresh token used twice, signal received, logout
 * token delivered or given up on, and consent given or withdrawn, with who
 * did it and by ID, never a token, a secret or a person's request reason;
 * read newest first a page at a time, exported as CSV or JSON Lines, and
 * kept for lanyard.audit.keep_for days.
 */
final class AuditLogTest extends TestCase
{
    use SignsIn;

    private const string TABLE = 'lanyard_audit_events';

    private Client $client;

    private User $ada;

    private string $adaId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'));
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->client = $this->registerApp('app');
        DB::table(self::TABLE)->delete();
        $this->ada = User::fixture('Ada');
        $this->adaId = (string) $this->ada->getKey();
    }

    public function test_an_app_sign_in_is_one_row_by_the_person_with_the_level_and_methods_and_no_token(): void
    {
        app(Clients::class)->setRefreshTokens($this->client, true);
        $this->host()->signIn($this->ada, 'high', ['pwd', 'otp']);
        $code = $this->codeFor($this->client);
        $tokens = $this->redeem($this->client, $code)->assertOk()->json();

        $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => $this->client->id,
            'client_secret' => $this->secretOf('app'),
        ])->assertOk();

        $session = AccessToken::query()->firstOrFail()->idp_session_id;
        $this->assertSame([[
            'occurred_at' => '2026-11-27 10:00:00',
            'actor_id' => null,
            'action' => 'client_settings_changed',
            'user_id' => null,
            'client_id' => $this->client->id,
            'group_id' => null,
            'details' => ['refresh_tokens' => true],
            'reason' => null,
        ], [
            'occurred_at' => '2026-11-27 10:00:00',
            'actor_id' => $this->adaId,
            'action' => 'signed_in',
            'user_id' => $this->adaId,
            'client_id' => $this->client->id,
            'group_id' => null,
            'details' => ['acr' => 'high', 'amr' => ['pwd', 'otp'], 'idp_session_id' => $session],
            'reason' => null,
        ]], $this->rows(), 'The refresh is no sign in.');
        $this->assertNoneOf([$code, $tokens['access_token'], $tokens['refresh_token'], $tokens['id_token'], $this->secretOf('app')]);
    }

    public function test_a_governance_change_is_one_row_with_its_actor_its_ids_in_columns_and_no_request_reason(): void
    {
        $operator = (string) User::fixture('Op')->getKey();
        $staff = app(Groups::class)->create('staff', 'Staff', $operator)->id;
        app(Members::class)->add('staff', $this->ada->email, null, null);
        app(AccessRequests::class)->setRequestable($this->client, true, $operator);
        $this->client->forceFill(['access' => ClientAccess::Assigned])->save();
        app(AccessRequests::class)->request($this->adaId, $this->client->id, 'Payroll closes on Friday');

        $this->assertSame([
            ['actor_id' => $operator, 'action' => 'group_created', 'user_id' => null, 'client_id' => null, 'group_id' => $staff, 'details' => ['group' => 'staff', 'display_name' => 'Staff']],
            ['actor_id' => null, 'action' => 'member_added', 'user_id' => $this->adaId, 'client_id' => null, 'group_id' => $staff, 'details' => ['group' => 'staff', 'expires_at' => null]],
            ['actor_id' => $operator, 'action' => 'client_requestable_set', 'user_id' => null, 'client_id' => $this->client->id, 'group_id' => null, 'details' => ['requestable' => 'yes']],
            ['actor_id' => $this->adaId, 'action' => 'requested', 'user_id' => $this->adaId, 'client_id' => $this->client->id, 'group_id' => null, 'details' => ['request_id' => $this->requestId()]],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0, 'reason' => 0]), $this->rows()));
        $this->assertNoneOf(['Payroll closes on Friday']);
    }

    public function test_a_refresh_token_used_twice_is_one_row_by_nobody(): void
    {
        app(Clients::class)->setRefreshTokens($this->client, true);
        $this->host()->signIn($this->ada);
        $tokens = $this->redeem($this->client, $this->codeFor($this->client))->assertOk()->json();
        $refresh = fn () => $this->post(route('lanyard.token'), ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->client->id, 'client_secret' => $this->secretOf('app')]);
        $refresh()->assertOk();

        $refresh()->assertBadRequest();

        $reused = array_values(array_filter($this->rows(), fn (array $row) => $row['action'] === 'refresh_token_reused'));
        $stored = DB::table('lanyard_refresh_tokens')->first();
        $this->assertNotNull($stored);
        $this->assertSame([[
            'occurred_at' => '2026-11-27 10:00:00',
            'actor_id' => null,
            'action' => 'refresh_token_reused',
            'user_id' => $this->adaId,
            'client_id' => $this->client->id,
            'group_id' => null,
            'details' => ['chain_id' => $stored->chain_id, 'idp_session_id' => $stored->idp_session_id],
            'reason' => null,
        ]], $reused);
        $this->assertNoneOf([$tokens['refresh_token'], $tokens['access_token']]);
    }

    public function test_a_signal_received_and_a_logout_token_delivered_or_given_up_on_are_one_row_each_by_nobody(): void
    {
        $events = app(Dispatcher::class);

        $events->dispatch(new SignalReceived('https://vendor.example', $this->client->id, 'https://schemas.openid.net/secevent/caep/event-type/session-revoked', 'jti-1', $this->adaId));
        $events->dispatch(new LogoutDelivered($this->client->id, 'session-1', 'event-1', $this->adaId));
        $events->dispatch(new LogoutFailed($this->client->id, 'session-2', null, 'http_400', null));

        $this->assertSame([
            ['actor_id' => null, 'action' => 'signal_received', 'user_id' => $this->adaId, 'client_id' => $this->client->id, 'group_id' => null,
                'details' => ['issuer' => 'https://vendor.example', 'event_type' => 'https://schemas.openid.net/secevent/caep/event-type/session-revoked', 'jti' => 'jti-1']],
            ['actor_id' => null, 'action' => 'logout_delivered', 'user_id' => $this->adaId, 'client_id' => $this->client->id, 'group_id' => null,
                'details' => ['idp_session_id' => 'session-1', 'security_event_id' => 'event-1']],
            ['actor_id' => null, 'action' => 'logout_failed', 'user_id' => null, 'client_id' => $this->client->id, 'group_id' => null,
                'details' => ['idp_session_id' => 'session-2', 'security_event_id' => null, 'error' => 'http_400']],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0, 'reason' => 0]), $this->rows()));
    }

    public function test_consent_given_is_a_row_by_the_person_and_withdrawn_a_row_by_whoever_withdrew_it(): void
    {
        $agent = $this->registerApp('desk');
        app(Clients::class)->setFirstParty($agent, false);
        $this->host()->signIn($this->ada);

        app(Consents::class)->remember($this->adaId, $agent, 'https://wiki.example/mcp', ['openid', 'mcp:use']);
        app(YourAgents::class)->withdraw($this->adaId, $agent->id);
        app(Consents::class)->withdraw($this->adaId, $agent->id);

        $this->assertSame([
            ['actor_id' => null, 'action' => 'client_registered', 'user_id' => null, 'client_id' => $agent->id, 'group_id' => null, 'details' => ['name' => 'desk', 'created' => true, 'secret_changed' => false]],
            ['actor_id' => null, 'action' => 'client_settings_changed', 'user_id' => null, 'client_id' => $agent->id, 'group_id' => null, 'details' => ['first_party' => false]],
            ['actor_id' => $this->adaId, 'action' => 'consent_given', 'user_id' => $this->adaId, 'client_id' => $agent->id, 'group_id' => null,
                'details' => ['resource' => 'https://wiki.example/mcp', 'scopes' => ['openid', 'mcp:use']]],
            ['actor_id' => $this->adaId, 'action' => 'consent_withdrawn', 'user_id' => $this->adaId, 'client_id' => $agent->id, 'group_id' => null, 'details' => []],
            ['actor_id' => null, 'action' => 'consent_withdrawn', 'user_id' => $this->adaId, 'client_id' => $agent->id, 'group_id' => null, 'details' => []],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0, 'reason' => 0]), $this->rows()));
    }

    public function test_a_change_the_host_makes_to_a_person_is_one_row_by_whoever_made_it(): void
    {
        app(Dispatcher::class)->dispatch(new PersonChanged(PersonChanged::INVITED, null, $this->adaId, ['invitation' => 'a1b2c3d4e5f60718']));

        $this->assertSame([
            ['actor_id' => $this->adaId, 'action' => 'person_invited', 'user_id' => null, 'client_id' => null, 'group_id' => null, 'details' => ['invitation' => 'a1b2c3d4e5f60718']],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0, 'reason' => 0]), $this->rows()));
    }

    public function test_a_persons_factors_reset_is_one_row_by_whoever_reset_them_with_the_reason(): void
    {
        $operator = (string) User::fixture('Op')->getKey();

        app(Dispatcher::class)->dispatch(new PersonChanged(PersonChanged::FACTORS_RESET, $this->adaId, $operator, ['factors' => ['totp', 'webauthn']], 'Lost her phone'));

        $this->assertSame([
            ['actor_id' => $operator, 'action' => 'factors_reset', 'user_id' => $this->adaId, 'client_id' => null, 'group_id' => null, 'details' => ['factors' => ['totp', 'webauthn']], 'reason' => 'Lost her phone'],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0]), $this->rows()));
    }

    /** The actions no event names are AuditLog's, and RecordInAuditLog's are the same, for code that still reads them there. */
    public function test_the_actions_no_event_names_are_named_on_the_audit_log(): void
    {
        $actions = ['signed_in', 'refresh_token_reused', 'signal_received', 'logout_delivered', 'logout_failed', 'consent_given', 'consent_withdrawn'];

        $this->assertSame($actions, [AuditLog::SIGNED_IN, AuditLog::REFRESH_TOKEN_REUSED, AuditLog::SIGNAL_RECEIVED, AuditLog::LOGOUT_DELIVERED, AuditLog::LOGOUT_FAILED, AuditLog::CONSENT_GIVEN, AuditLog::CONSENT_WITHDRAWN]);
        $this->assertSame($actions, [RecordInAuditLog::SIGNED_IN, RecordInAuditLog::REFRESH_TOKEN_REUSED, RecordInAuditLog::SIGNAL_RECEIVED, RecordInAuditLog::LOGOUT_DELIVERED, RecordInAuditLog::LOGOUT_FAILED, RecordInAuditLog::CONSENT_GIVEN, RecordInAuditLog::CONSENT_WITHDRAWN]);
        $this->assertSame('audit_exported', AuditLog::EXPORTED);
    }

    /** Apply now with the level as it was changes nothing else, and is still a row by whoever applied it. */
    public function test_a_minimum_applied_now_unchanged_is_a_row_by_whoever_applied_it(): void
    {
        $operator = (string) User::fixture('Op')->getKey();
        $staff = app(Groups::class)->create('staff', null, null)->id;
        app(Groups::class)->setMinimumAcr('staff', 'high', null);
        app(Clients::class)->setMinimumAcr($this->client, 'high', null);
        DB::table(self::TABLE)->delete();

        app(Clients::class)->applySettings($this->client, [], applyNow: true, actorId: $operator);
        app(Clients::class)->applySettings($this->client, ['min_acr' => 'high'], applyNow: true);
        app(Groups::class)->applySettings('staff', ['min_acr' => 'high'], applyNow: true, actorId: $operator);

        $this->assertSame([
            ['actor_id' => $operator, 'action' => 'minimum_applied', 'user_id' => null, 'client_id' => $this->client->id, 'group_id' => null, 'details' => ['min_acr' => 'high']],
            ['actor_id' => null, 'action' => 'minimum_applied', 'user_id' => null, 'client_id' => $this->client->id, 'group_id' => null, 'details' => ['min_acr' => 'high']],
            ['actor_id' => $operator, 'action' => 'minimum_applied', 'user_id' => null, 'client_id' => null, 'group_id' => $staff, 'details' => ['group' => 'staff', 'min_acr' => 'high']],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0, 'reason' => 0]), $this->rows()));
    }

    /** A level set and applied now reads in the order it happened: set, then applied. */
    public function test_a_minimum_set_and_applied_now_is_the_set_row_then_the_applied_row(): void
    {
        $operator = (string) User::fixture('Op')->getKey();
        $staff = app(Groups::class)->create('staff', null, null)->id;
        DB::table(self::TABLE)->delete();

        app(Clients::class)->applySettings($this->client, ['min_acr' => 'high'], applyNow: true, actorId: $operator);
        app(Groups::class)->applySettings('staff', ['min_acr' => 'high'], applyNow: true, actorId: $operator);

        $this->assertSame([
            ['actor_id' => $operator, 'action' => 'client_minimum_set', 'user_id' => null, 'client_id' => $this->client->id, 'group_id' => null, 'details' => ['min_acr' => 'high']],
            ['actor_id' => $operator, 'action' => 'minimum_applied', 'user_id' => null, 'client_id' => $this->client->id, 'group_id' => null, 'details' => ['min_acr' => 'high']],
            ['actor_id' => $operator, 'action' => 'group_minimum_set', 'user_id' => null, 'client_id' => null, 'group_id' => $staff, 'details' => ['group' => 'staff', 'min_acr' => 'high']],
            ['actor_id' => $operator, 'action' => 'minimum_applied', 'user_id' => null, 'client_id' => null, 'group_id' => $staff, 'details' => ['group' => 'staff', 'min_acr' => 'high']],
        ], array_map(fn (array $row) => array_diff_key($row, ['occurred_at' => 0, 'reason' => 0]), $this->rows()));
    }

    /**
     * Ada, in staff, is signed in to two apps. A minimum set and applied
     * now at the first, then at staff, reads set, applied, then the logout
     * token it delivered: the row comes before the sign-outs it makes.
     */
    public function test_a_minimum_applied_now_is_logged_before_the_sign_outs_it_makes(): void
    {
        $other = $this->registerApp('other');
        app(Groups::class)->create('staff', null, null);
        app(Members::class)->add('staff', $this->ada->email, null, null);
        $this->host()->signIn($this->ada, 'low');
        $this->signInTo($this->client);
        $this->signInTo($other);
        DB::table(self::TABLE)->delete();

        app(Clients::class)->applySettings($this->client, ['min_acr' => 'high'], applyNow: true, actorId: 'op');
        $this->assertSame(['client_minimum_set', 'minimum_applied', 'logout_delivered'], array_column($this->rows(), 'action'));
        DB::table(self::TABLE)->delete();

        app(Groups::class)->applySettings('staff', ['min_acr' => 'high'], applyNow: true, actorId: 'op');
        $this->assertSame(['group_minimum_set', 'minimum_applied', 'logout_delivered'], array_column($this->rows(), 'action'));
    }

    /**
     * Ada, in staff, is signed in to the app. Apply now where no minimum
     * would result (none kept, or one cleared with it) is refused under
     * min_acr, changes nothing and signs nobody out.
     */
    public function test_apply_now_without_a_minimum_is_refused_and_signs_nobody_out(): void
    {
        $other = $this->registerApp('other');
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->create('ops', null, null);
        app(Members::class)->add('staff', $this->ada->email, null, null);
        app(Members::class)->add('ops', $this->ada->email, null, null);
        $this->host()->signIn($this->ada, 'low');
        $this->signInTo($this->client);
        $this->signInTo($other);
        app(Clients::class)->setMinimumAcr($this->client, 'high', null);
        app(Groups::class)->setMinimumAcr('staff', 'high', null);
        DB::table(self::TABLE)->delete();

        foreach ([
            'a client with none' => fn () => app(Clients::class)->applySettings($other, [], applyNow: true),
            'a client\'s cleared with it' => fn () => app(Clients::class)->applySettings($this->client, ['min_acr' => null], applyNow: true),
            'a group with none' => fn () => app(Groups::class)->applySettings('ops', [], applyNow: true),
            'a group\'s cleared with it' => fn () => app(Groups::class)->applySettings('staff', ['min_acr' => null], applyNow: true),
            'a group made with none' => fn () => app(Groups::class)->applySettings('qa', ['display_name' => 'QA'], applyNow: true, create: true),
        ] as $case => $applied) {
            try {
                $applied();
                $this->fail("{$case}: it was not refused.");
            } catch (ValidationException $refusal) {
                $this->assertSame(['min_acr'], array_keys($refusal->errors()), $case);
            }
        }

        $this->assertSame([], $this->rows());
        $this->assertDatabaseMissing('lanyard_security_events', ['type' => 'minimum.raised']);
        $this->assertSame(['high', null], [$this->client->refresh()->min_acr, $other->refresh()->min_acr]);
        $this->assertSame(['high', null], [app(Groups::class)->named('staff')->min_acr, app(Groups::class)->named('ops')->min_acr]);
        $this->assertNull(Group::query()->firstWhere('name', 'qa'));
    }

    /** lanyard:apply-minimum is a row by nobody, naming the provider's level and no app or group, before the sign outs it makes. */
    public function test_the_providers_minimum_applied_now_is_a_row_by_nobody_before_its_sign_outs(): void
    {
        $this->host()->signIn($this->ada, 'low');
        $this->signInTo($this->client);
        DB::table(self::TABLE)->delete();
        config(['lanyard.minimum_acr' => 'high']);

        $this->assertSame(0, Artisan::call('lanyard:apply-minimum'));

        $rows = $this->rows();
        $this->assertSame(
            ['actor_id' => null, 'action' => 'minimum_applied', 'user_id' => null, 'client_id' => null, 'group_id' => null, 'details' => ['min_acr' => 'high']],
            array_diff_key($rows[0], ['occurred_at' => 0, 'reason' => 0]),
        );
        $this->assertSame(['minimum_applied', 'logout_delivered'], array_column($rows, 'action'));
    }

    public function test_nothing_is_written_for_a_change_rolled_back(): void
    {
        try {
            DB::transaction(function () {
                app(Groups::class)->create('staff', null, null);

                throw new RuntimeException('The caller changed its mind.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->rows());
    }

    public function test_a_page_is_newest_first_filtered_and_hands_on_where_the_next_one_starts(): void
    {
        $log = app(AuditLog::class);
        $log->record('member_added', 'op', 'ada', groupId: 1);
        $this->travel(1)->minutes();
        $log->record('member_added', 'op', 'bob', groupId: 1);
        $log->record('signed_in', 'ada', 'ada', 'app');
        $log->record('member_added', null, 'cy', groupId: 2);
        $this->travel(1)->minutes();
        $log->record('member_added', 'op', 'dee', groupId: 1, reason: 'Joined the team');

        $first = $log->page(new AuditFilter(actions: ['member_added'], groupId: 1), limit: 2);
        $second = $log->page(new AuditFilter(actions: ['member_added'], groupId: 1), before: $first['before'], limit: 2);

        $this->assertSame(['dee', 'bob'], array_map(fn (AuditEvent $event) => $event->userId, $first['events']));
        $this->assertSame(['ada'], array_map(fn (AuditEvent $event) => $event->userId, $second['events']));
        $this->assertNull($second['before']);
        $this->assertSame('Joined the team', $first['events'][0]->reason);
        $this->assertSame('2026-11-27T10:02:00+00:00', $first['events'][0]->occurredAt->format(DATE_ATOM));

        $this->assertSame(['ada'], array_map(fn (AuditEvent $event) => $event->userId, $log->page(new AuditFilter(actorId: 'ada'))['events']));
        $this->assertSame(['ada'], array_map(fn (AuditEvent $event) => $event->userId, $log->page(new AuditFilter(clientId: 'app'))['events']));
        $this->assertSame(['cy'], array_map(fn (AuditEvent $event) => $event->userId, $log->page(new AuditFilter(userId: 'cy'))['events']));
        $this->assertSame(['cy', 'ada', 'bob'], array_map(fn (AuditEvent $event) => $event->userId, $log->page(new AuditFilter(
            since: CarbonImmutable::parse('2026-11-27 10:01:00', 'UTC'),
            until: CarbonImmutable::parse('2026-11-27 10:02:00', 'UTC'),
        ))['events']));
    }

    public function test_a_filter_by_clients_reads_any_of_them_and_an_empty_list_reads_none(): void
    {
        $log = app(AuditLog::class);
        $log->record('signed_in', 'ada', 'ada', 'app');
        $log->record('signed_in', 'bob', 'bob', 'https://agent.example/client.json');
        $log->record('signed_in', 'cy', 'cy', 'other');
        $log->record('member_added', 'op', 'dee', groupId: 1);
        $people = fn (AuditFilter $filter) => array_map(fn (AuditEvent $event) => $event->userId, $log->page($filter)['events']);

        $this->assertSame(['bob', 'ada'], $people(new AuditFilter(clientIds: ['app', 'https://agent.example/client.json'])));
        $this->assertSame(['bob'], $people(new AuditFilter(actions: ['signed_in'], clientIds: ['https://agent.example/client.json', 'gone'])));
        $this->assertSame([], $people(new AuditFilter(clientIds: [])));
        $this->assertSame(['dee', 'cy', 'bob', 'ada'], $people(new AuditFilter));

        $lines = iterator_to_array($log->export(new AuditFilter(clientIds: []), ExportFormat::Csv, 'owner'), false);

        $this->assertCount(1, $lines);
        $this->assertSame(['format' => 'csv', 'filter' => ['client_ids' => []]], $this->rows()[4]['details']);
    }

    public function test_csv_export_neutralises_cells_a_spreadsheet_would_run_and_records_who_exported_what(): void
    {
        $log = app(AuditLog::class);
        $log->record('member_added', '=cmd|calc', '+ada', 'app', 1, ['group' => '@staff'], "-1+1\tthen \"quoted\"");
        $log->record('signed_in', 'bob', 'bob', 'app', details: ['amr' => ["\rpwd"]]);

        [$first, $second] = $this->ids();

        $csv = implode('', iterator_to_array(app(AuditLog::class)->export(new AuditFilter(clientId: 'app'), ExportFormat::Csv, 'owner'), false));

        $this->assertSame(
            "\"id\",\"occurred_at\",\"actor_id\",\"action\",\"user_id\",\"client_id\",\"group_id\",\"reason\",\"details\"\r\n"
            ."\"{$second}\",\"2026-11-27T10:00:00Z\",\"bob\",\"signed_in\",\"bob\",\"app\",\"\",\"\",\"{\"\"amr\"\":[\"\"\\rpwd\"\"]}\"\r\n"
            ."\"{$first}\",\"2026-11-27T10:00:00Z\",\"'=cmd|calc\",\"member_added\",\"'+ada\",\"app\",\"1\",\"'-1+1\tthen \"\"quoted\"\"\",\"{\"\"group\"\":\"\"@staff\"\"}\"\r\n",
            $csv,
        );
        $this->assertSame(['owner', 'audit_exported', ['format' => 'csv', 'filter' => ['client_id' => 'app']]], [
            $this->rows()[2]['actor_id'], $this->rows()[2]['action'], $this->rows()[2]['details'],
        ]);
    }

    public function test_a_cell_starting_with_any_formula_character_gets_a_quote_in_front(): void
    {
        foreach (['=1', '+1', '-1', '@1', "\t1", "\r1"] as $i => $value) {
            app(AuditLog::class)->record("action-{$i}", $value);
        }

        // The export's own row comes first, newest.
        $lines = explode("\r\n", trim(implode('', iterator_to_array(app(AuditLog::class)->export(new AuditFilter(actorId: null), ExportFormat::Csv, null), false))));

        $this->assertSame(["'\r1", "'\t1", "'@1", "'-1", "'+1", "'=1"], array_map(fn (string $line) => str_getcsv($line, escape: '')[2], array_slice($lines, 2, 6)));
    }

    public function test_json_lines_export_is_one_object_a_line_newest_first_with_the_details_as_an_object(): void
    {
        $log = app(AuditLog::class);
        $log->record('member_added', 'op', 'ada', null, 7, ['group' => 'staff'], 'Joined');
        $this->travel(1)->minutes();
        $log->record('signed_in', 'ada', 'ada', 'app');

        [$first, $second] = $this->ids();

        $lines = iterator_to_array($log->export(new AuditFilter(actions: ['member_added', 'signed_in']), ExportFormat::JsonLines, 'owner'), false);

        $this->assertSame([
            '{"id":'.$second.',"occurred_at":"2026-11-27T10:01:00Z","actor_id":"ada","action":"signed_in","user_id":"ada","client_id":"app","group_id":null,"reason":null,"details":{}}'."\n",
            '{"id":'.$first.',"occurred_at":"2026-11-27T10:00:00Z","actor_id":"op","action":"member_added","user_id":"ada","client_id":null,"group_id":7,"reason":"Joined","details":{"group":"staff"}}'."\n",
        ], $lines);
        $this->assertSame(['format' => 'jsonl', 'filter' => ['actions' => ['member_added', 'signed_in']]], $this->rows()[2]['details']);
    }

    public function test_prune_deletes_rows_older_than_the_audit_log_keeps(): void
    {
        $log = app(AuditLog::class);
        $log->record('old', null);
        $this->travel(1)->days();
        $log->record('newer', null);
        $this->travel(364)->days();
        $this->travel(1)->minutes();

        $this->assertSame(0, Artisan::call('lanyard:prune'));
        $this->assertSame(['newer'], array_column($this->rows(), 'action'));

        config(['lanyard.audit.keep_for' => 30]);
        $this->assertSame(0, Artisan::call('lanyard:prune'));
        $this->assertSame([], $this->rows());
    }

    public function test_a_keep_for_left_null_or_0_keeps_every_row(): void
    {
        app(AuditLog::class)->record('old', null);
        $this->travel(3650)->days();

        foreach ([null, 0] as $keepFor) {
            config(['lanyard.audit.keep_for' => $keepFor]);
            $this->assertSame(0, Artisan::call('lanyard:prune'));
            $this->assertSame(['old'], array_column($this->rows(), 'action'));
        }
    }

    /** @return list<array<string, mixed>> each row as stored, its details decoded, oldest first */
    private function rows(): array
    {
        return array_values(DB::table(self::TABLE)->orderBy('id')->get()->map(fn (object $row) => [
            'occurred_at' => substr((string) $row->occurred_at, 0, 19),
            'actor_id' => $row->actor_id,
            'action' => $row->action,
            'user_id' => $row->user_id,
            'client_id' => $row->client_id,
            'group_id' => $row->group_id === null ? null : (int) $row->group_id,
            'details' => json_decode((string) $row->details, true),
            'reason' => $row->reason,
        ])->all());
    }

    /** @param  list<string>  $secrets */
    private function assertNoneOf(array $secrets): void
    {
        $table = json_encode(DB::table(self::TABLE)->get()->all(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, (string) $table);
        }
    }

    /** @return list<int> the rows' IDs, oldest first: a sequence that other tests' rolled back rows moved on (PostgreSQL, MySQL) */
    private function ids(): array
    {
        return array_values(DB::table(self::TABLE)->orderBy('id')->pluck('id')->map(fn (mixed $id) => (int) $id)->all());
    }

    private function requestId(): int
    {
        return (int) DB::table('lanyard_access_requests')->value('id');
    }
}

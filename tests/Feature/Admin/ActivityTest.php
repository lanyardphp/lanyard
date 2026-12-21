<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Keyring\Enums\Assurance;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Audit\AuditLog;
use Lanyard\Models\Client;
use Lanyard\Models\SignalSender;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\SsfDeliveries;
use Lanyard\SecurityEvents\Streams;
use Tests\Feature\Oidc\OidcTestCase;

/**
 * The console's activity: the audit log newest first, one line a row with
 * names looked up now, a chip per kind of row, the signals sent on each
 * stream and the senders signals come from. Only an owner exports, with a
 * verification from the last five minutes, and the export is audited.
 */
class ActivityTest extends OidcTestCase
{
    private const string TABLE = 'lanyard_audit_events';

    private User $owner;

    private Client $payroll;

    private Client $agent;

    private User $dana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00'));
        $this->owner = $this->activeAdmin(Role::Owner, RoleScope::everything());
        $this->owner->forceFill(['name' => 'Sam Okafor'])->save();
        $this->payroll = $this->makeClient('Payroll', 'https://payroll.test', access: ClientAccess::Assigned);
        $this->agent = Client::query()->forceCreate([
            'id' => 'https://agent.example/client.json',
            'name' => 'Research assistant',
            'secret' => null,
            'redirect_uris' => ['http://127.0.0.1/callback'],
            'post_logout_redirect_uris' => [],
            'grant_types' => ['authorization_code'],
            'scopes' => ['openid'],
            'access' => ClientAccess::Everyone,
            'first_party' => false,
            'metadata_document' => true,
        ]);
        $this->dana = User::factory()->create(['name' => 'Dana Reyes']);
        DB::table(self::TABLE)->delete();
    }

    public function test_the_log_is_newest_first_one_line_a_row_with_names_and_who_did_it(): void
    {
        $staff = app(Groups::class)->create('staff', 'Staff', null);
        DB::table(self::TABLE)->delete();
        $log = app(AuditLog::class);
        $owner = (string) $this->owner->id;
        $dana = (string) $this->dana->id;
        $log->record('member_added', $owner, $dana, groupId: $staff->id, details: ['group' => 'staff']);
        $log->record('member_removed', $owner, 'gone-person', groupId: 99, details: ['group' => 'ops']);
        $this->travel(2)->minutes();
        $log->record('signed_in', $dana, $dana, $this->payroll->id, details: ['acr' => 'aal2', 'amr' => ['pwd', 'otp'], 'idp_session_id' => 'secret-ish']);
        $log->record('consent_given', $dana, $dana, $this->agent->id, details: ['resource' => null, 'scopes' => ['openid']]);
        $log->record('client_minimum_set', $owner, null, $this->payroll->id, details: ['min_acr' => null]);
        $log->record('signal_received', null, $dana, null, details: ['issuer' => 'https://mdm.example', 'event_type' => 'https://schemas.openid.net/secevent/caep/event-type/credential-change', 'jti' => 'x']);
        $log->record('logout_failed', null, $dana, $this->payroll->id, details: ['error' => 'HTTP 503']);
        $log->record('requested', $dana, $dana, $this->payroll->id, details: ['request_id' => 1]);

        $this->console()->get(route('admin.activity'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/activity')->where('kind', 'all')->where('before', null));
        $lines = $this->console()->get(route('admin.activity'))->inertiaProps('lines');

        $this->assertSame([
            ['2026-11-27T10:02:00+00:00', 'access', 'Access requested · Dana Reyes · Payroll', false],
            ['2026-11-27T10:02:00+00:00', 'logout', 'Logout token not delivered · Dana Reyes · Payroll', false],
            ['2026-11-27T10:02:00+00:00', 'signal', 'Signal received · Dana Reyes · https://mdm.example · credential-change', true],
            ['2026-11-27T10:02:00+00:00', 'access', 'App minimum set · Payroll · none · by Sam Okafor', false],
            ['2026-11-27T10:02:00+00:00', 'consent', 'Consent given · Dana Reyes · Research assistant (agent.example)', true],
            ['2026-11-27T10:02:00+00:00', 'sign-in', 'Signed in · Dana Reyes · Payroll · aal2', true],
            ['2026-11-27T10:00:00+00:00', 'access', 'Member removed · gone-person · ops · by Sam Okafor', false],
            ['2026-11-27T10:00:00+00:00', 'access', 'Member added · Dana Reyes · Staff · by Sam Okafor', false],
        ], array_map(fn (array $line) => [$line['at'], $line['key'], $line['text'], $line['wentWell']], $lines));
    }

    public function test_a_page_holds_a_hundred_rows_and_says_where_the_next_starts(): void
    {
        foreach (range(1, 101) as $i) {
            app(AuditLog::class)->record("action_{$i}", null);
        }

        $first = $this->console()->get(route('admin.activity'))->inertiaProps();
        $second = $this->console()->get(route('admin.activity', ['before' => $first['before']]))->inertiaProps();

        $this->assertCount(100, $first['lines']);
        $this->assertSame('Action 101', $first['lines'][0]['text']);
        $this->assertSame(['Action 1'], array_column($second['lines'], 'text'));
        $this->assertNull($second['before']);
    }

    public function test_each_chip_reads_its_own_kind_of_row(): void
    {
        $log = app(AuditLog::class);
        $dana = (string) $this->dana->id;
        $log->record('signed_in', $dana, $dana, $this->payroll->id);
        $log->record('signed_in', $dana, $dana, $this->agent->id);
        $log->record('assigned', null, $dana, $this->payroll->id);
        $log->record('logout_delivered', null, $dana, $this->payroll->id);
        $log->record('stream_set', null, null, $this->payroll->id);
        $log->record('admin_role_activated', $dana, $dana, details: ['role' => 'owner']);
        $chip = fn (string $kind) => array_column($this->console()->get(route('admin.activity', ['kind' => $kind]))->inertiaProps('lines'), 'text');

        $this->assertSame(['Signed in · Dana Reyes · Research assistant (agent.example)', 'Signed in · Dana Reyes · Payroll'], $chip('sign-ins'));
        $this->assertSame(['Assigned · Dana Reyes · Payroll'], $chip('access'));
        $this->assertSame(['Logout token delivered · Dana Reyes · Payroll'], $chip('logout'));
        $this->assertSame(['Stream set · Payroll'], $chip('signals'));
        $this->assertSame(['Signed in · Dana Reyes · Research assistant (agent.example)'], $chip('agents'));
        $this->assertCount(6, $chip('all'));
        $this->assertCount(6, $chip('nonsense'));
    }

    public function test_an_owner_exports_what_a_chip_reads_as_csv_or_json_lines_and_the_export_is_audited(): void
    {
        $log = app(AuditLog::class);
        $dana = (string) $this->dana->id;
        $log->record('signed_in', $dana, $dana, $this->payroll->id, details: ['acr' => 'aal2']);
        $log->record('signed_in', $dana, $dana, $this->agent->id);
        $log->record('assigned', null, $dana, $this->payroll->id);

        $csv = $this->console()->post(route('admin.activity.export'), ['kind' => 'sign-ins', 'format' => 'csv']);

        $csv->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('activity-sign-ins-20261127-100000.csv');
        $this->assertStringContainsString('no-store', (string) $csv->headers->get('Cache-Control'));
        $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\r\n", trim($csv->streamedContent())));
        $this->assertSame(['id', 'occurred_at', 'actor_id', 'action', 'user_id', 'client_id', 'group_id', 'reason', 'details'], $rows[0]);
        $this->assertSame([[$this->agent->id, 'signed_in'], [$this->payroll->id, 'signed_in']], array_map(fn (array $row) => [$row[5], $row[3]], array_slice($rows, 1)));

        $jsonl = $this->console()->post(route('admin.activity.export'), ['kind' => 'agents', 'format' => 'jsonl']);

        $jsonl->assertOk()->assertDownload('activity-agents-20261127-100000.jsonl');
        $this->assertSame('application/jsonl; charset=UTF-8', $jsonl->headers->get('Content-Type'));
        $lines = array_map(fn (string $line) => json_decode($line, true), explode("\n", trim($jsonl->streamedContent())));
        $this->assertSame([[$this->agent->id, 'signed_in']], array_map(fn (array $line) => [$line['client_id'], $line['action']], $lines));

        $this->assertSame([
            [(string) $this->owner->id, AuditLog::EXPORTED, ['format' => 'csv', 'filter' => ['actions' => ['signed_in']]]],
            [(string) $this->owner->id, AuditLog::EXPORTED, ['format' => 'jsonl', 'filter' => ['client_ids' => [$this->agent->id]]]],
        ], DB::table(self::TABLE)->where('action', AuditLog::EXPORTED)->orderBy('id')->get()->map(fn (object $row) => [$row->actor_id, $row->action, json_decode((string) $row->details, true)])->all());
    }

    public function test_only_an_owner_exports_and_only_an_owner_is_offered_it(): void
    {
        $this->console()->get(route('admin.activity'))
            ->assertInertia(fn (Assert $page) => $page->where('canExport', true)->where('csrfToken', fn (mixed $token) => is_string($token) && $token !== ''));

        foreach ([Role::AppAdmin, Role::AccessAdmin] as $role) {
            $this->flushSession();
            $admin = $this->activeAdmin($role, RoleScope::everything());

            $this->actingAs($admin)->withAssurance(Assurance::AAL2)->get(route('admin.activity'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('canExport', false)->where('csrfToken', null));
            $this->actingAs($admin)->withAssurance(Assurance::AAL2)
                ->post(route('admin.activity.export'), ['format' => 'csv'])
                ->assertForbidden();
        }

        $this->assertSame(0, DB::table(self::TABLE)->where('action', AuditLog::EXPORTED)->count());
    }

    public function test_exporting_wants_a_verification_from_the_last_five_minutes(): void
    {
        $this->console()->freshAt(now()->subMinutes(6))
            ->post(route('admin.activity.export'), ['format' => 'csv'])
            ->assertRedirect(route('keyring.confirm.challenge'));
        $this->assertSame(0, DB::table(self::TABLE)->where('action', AuditLog::EXPORTED)->count());

        $this->console()->freshAt(now()->subMinutes(4))
            ->post(route('admin.activity.export'), ['format' => 'csv'])
            ->assertOk();
        $this->assertSame(1, DB::table(self::TABLE)->where('action', AuditLog::EXPORTED)->count());
    }

    public function test_an_export_names_its_format(): void
    {
        $this->console()->post(route('admin.activity.export'), ['format' => 'xlsx'])->assertSessionHasErrors('format');
        $this->console()->post(route('admin.activity.export'), ['format' => 'csv', 'kind' => 'everything'])->assertSessionHasErrors('kind');
        $this->assertSame(0, DB::table(self::TABLE)->where('action', AuditLog::EXPORTED)->count());
    }

    public function test_the_signal_panels_show_each_stream_and_sender_with_their_last_signal(): void
    {
        $billing = $this->makeClient('Billing', 'https://billing.test');
        $streams = app(Streams::class);
        $payrollStream = $streams->setByOperator($this->payroll, Stream::POLL, null);
        $streams->setByOperator($billing, Stream::POLL, null);
        $this->deliveries($payrollStream, [
            ['status' => 'delivered', 'attempts' => 1, 'delivered_at' => '2026-11-27 09:30:00'],
            ['status' => 'delivered', 'attempts' => 1, 'delivered_at' => '2026-11-27 09:44:00'],
            ['status' => 'pending', 'attempts' => 2, 'last_status' => 503, 'updated_at' => '2026-11-27 09:50:00', 'next_attempt_at' => '2026-11-27 10:20:00'],
            ['status' => 'pending', 'attempts' => 0],
            ['status' => 'failed', 'attempts' => 6],
        ]);
        SignalSender::query()->forceCreate([
            'issuer' => 'https://mdm.example',
            'jwks' => '{"keys":[]}',
            'event_types' => [Streams::CREDENTIAL_CHANGE, Streams::SESSION_REVOKED],
            'email_subjects' => false,
        ]);
        SignalSender::query()->forceCreate(['issuer' => 'https://quiet.example', 'jwks' => '{"keys":[]}', 'event_types' => [], 'email_subjects' => false, 'client_id' => $billing->id]);
        foreach (['2026-11-27 09:40:00', '2026-11-27 09:44:00'] as $at) {
            DB::table('lanyard_received_signals')->insert(['issuer' => 'https://mdm.example', 'jti_hash' => hash('sha256', $at), 'issued_at' => $at, 'received_at' => $at]);
        }

        $this->console()->get(route('admin.activity'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sent', [
                    ['app' => 'Billing', 'status' => 'enabled', 'deliveredAt' => null, 'queued' => 0, 'failed' => 0, 'lastAnswer' => null, 'triedAt' => null, 'nextTryAt' => null],
                    ['app' => 'Payroll', 'status' => 'enabled', 'deliveredAt' => '2026-11-27T09:44:00+00:00', 'queued' => 2, 'failed' => 1, 'lastAnswer' => 503, 'triedAt' => '2026-11-27T09:50:00+00:00', 'nextTryAt' => '2026-11-27T10:20:00+00:00'],
                ])
                ->where('received', [
                    ['issuer' => 'https://mdm.example', 'app' => null, 'events' => ['credential-change', 'session-revoked'], 'receivedAt' => '2026-11-27T09:44:00+00:00'],
                    ['issuer' => 'https://quiet.example', 'app' => 'Billing', 'events' => [], 'receivedAt' => null],
                ]));
    }

    /**
     * Rows in the outbox for the stream, each for an event of its own (one
     * delivery per event, client and channel).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function deliveries(Stream $stream, array $rows): void
    {
        foreach ($rows as $row) {
            $eventId = (string) Str::ulid();
            DB::table('lanyard_security_events')->insert([
                'id' => $eventId,
                'type' => SecurityEvents::CREDENTIAL_CHANGED,
                'target_type' => 'user',
                'txn' => (string) Str::uuid(),
                'occurred_at' => now(),
                'created_at' => now(),
            ]);
            DB::table('lanyard_event_deliveries')->insert([
                'event_id' => $eventId,
                'client_id' => $stream->client_id,
                'channel' => SsfDeliveries::POLL,
                'stream_id' => $stream->id,
                'jti' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
                ...$row,
            ]);
        }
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

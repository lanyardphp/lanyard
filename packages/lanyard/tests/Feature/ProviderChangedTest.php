<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;
use Lanyard\Models\SigningKey;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Signals\Senders;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * Changes to the provider's own setup in the audit log, one row each with
 * whoever the caller named: a client registered, a setting of its changed
 * (Clients::applySettings() too, which takes them all in one transaction),
 * its stream set or removed, a signing key rotated or revoked, a signal
 * sender saved or removed; and a group's settings applied in one go
 * (Groups::applySettings()). Never a secret.
 */
final class ProviderChangedTest extends TestCase
{
    use SignsIn;

    private const string TABLE = 'lanyard_audit_events';

    private const string OP = 'op-7';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'));
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->client = $this->registerApp('app');
        DB::table(self::TABLE)->delete();
    }

    public function test_registering_a_client_is_one_row_by_whoever_registered_it_and_its_settings_changed_name_them_too(): void
    {
        $clients = app(Clients::class);
        $registrations = app(ClientRegistrations::class);

        $new = $clients->register($registrations->make(name: 'Payroll', redirectUris: ['https://payroll.example/callback'], secret: $this->secretOf('payroll')), self::OP);
        $clients->register($registrations->make(name: 'Payroll', redirectUris: ['https://payroll.example/callback'], id: $new->id, secret: $this->secretOf('payroll'), requestable: true), self::OP);
        $clients->register($registrations->make(name: 'Payroll 2', redirectUris: ['https://payroll.example/callback'], id: $new->id, secret: $this->secretOf('payroll-2')), null);

        $this->assertRowsInAnyOrder([
            [self::OP, 'client_registered', $new->id, ['name' => 'Payroll', 'created' => true, 'secret_changed' => false]],
            [self::OP, 'client_registered', $new->id, ['name' => 'Payroll', 'created' => false, 'secret_changed' => false]],
            [self::OP, 'client_requestable_set', $new->id, ['requestable' => 'yes']],
            [null, 'client_registered', $new->id, ['name' => 'Payroll 2', 'created' => false, 'secret_changed' => true]],
        ]);
        $this->assertNoneOf([$this->secretOf('payroll'), $this->secretOf('payroll-2')]);
    }

    public function test_each_client_setting_changed_is_one_row_with_its_new_value_and_one_left_as_it_was_none(): void
    {
        $clients = app(Clients::class);

        foreach ([1, 2] as $time) {
            $clients->setInitiateLoginUri($this->client, 'https://app.example/login', self::OP);
            $clients->setRefreshTokens($this->client, true, self::OP);
            $clients->setFirstParty($this->client, false, self::OP);
            app(Resources::class)->set($this->client, ['https://app.example/mcp'], self::OP);
        }

        $clients->setRefreshTokens($this->client, false, null);

        $this->assertSame([
            [self::OP, 'client_settings_changed', $this->client->id, ['initiate_login_uri' => 'https://app.example/login']],
            [self::OP, 'client_settings_changed', $this->client->id, ['refresh_tokens' => true]],
            [self::OP, 'client_settings_changed', $this->client->id, ['first_party' => false]],
            [self::OP, 'client_settings_changed', $this->client->id, ['resources' => ['https://app.example/mcp']]],
            [null, 'client_settings_changed', $this->client->id, ['refresh_tokens' => false]],
        ], $this->rows());
    }

    public function test_settings_applied_together_are_each_a_row_by_the_one_actor_and_those_left_out_stay(): void
    {
        app(Groups::class)->create('staff', null, null);
        DB::table(self::TABLE)->delete();

        $outcome = app(Clients::class)->applySettings($this->client, [
            'requestable' => true,
            'min_acr' => 'high',
            'claims' => ['work_email' => 'email'],
            'claim_groups' => ['staff'],
            'initiate_login_uri' => 'https://app.example/login',
            'refresh_tokens' => true,
            'stream' => ['delivery_method' => Stream::PUSH, 'endpoint_url' => 'https://app.example/ssf'],
            'subject_format' => Stream::ISS_SUB,
            'resources' => ['https://app.example/mcp'],
            'first_party' => false,
            'access' => ['staff'],
        ], actorId: self::OP);

        $this->assertSame(['losing' => [], 'signed_out' => []], $outcome);
        $id = $this->client->id;
        $this->assertRowsInAnyOrder([
            [self::OP, 'client_requestable_set', $id, ['requestable' => 'yes']],
            [self::OP, 'client_minimum_set', $id, ['min_acr' => 'high']],
            [self::OP, 'client_claim_mapped', $id, ['claim' => 'work_email', 'path' => 'email']],
            [self::OP, 'claim_group_added', $id, ['group' => 'staff']],
            [self::OP, 'client_settings_changed', $id, ['initiate_login_uri' => 'https://app.example/login']],
            [self::OP, 'client_settings_changed', $id, ['refresh_tokens' => true]],
            [self::OP, 'stream_set', $id, ['delivery_method' => Stream::PUSH, 'endpoint_url' => 'https://app.example/ssf', 'created_by' => 'operator']],
            [self::OP, 'stream_set', $id, ['subject_format' => 'iss_sub']],
            [self::OP, 'client_settings_changed', $id, ['resources' => ['https://app.example/mcp']]],
            [self::OP, 'client_settings_changed', $id, ['first_party' => false]],
            [self::OP, 'assigned', $id, ['group' => 'staff', 'expires_at' => null]],
            [self::OP, 'client_access_set', $id, ['access' => 'assigned']],
        ]);

        $client = Client::query()->findOrFail($this->client->id);
        $this->assertSame([true, 'high', ['work_email' => 'email'], 'https://app.example/login', true, false, ClientAccess::Assigned], [
            $client->requestable, $client->min_acr, $client->claim_map, $client->initiate_login_uri, $client->handlesGrant('refresh_token'), $client->first_party, $client->access,
        ]);

        DB::table(self::TABLE)->delete();
        app(Clients::class)->applySettings($client, ['stream' => null], actorId: self::OP);
        app(Clients::class)->applySettings($client, []);

        $this->assertSame([[self::OP, 'stream_removed', $client->id, []]], $this->rows());
        $this->assertNull(app(Streams::class)->of($client));
        $this->assertSame('high', $client->min_acr, 'A setting left out stays.');
    }

    public function test_settings_applied_to_a_copy_loaded_before_another_change_keep_that_change(): void
    {
        $clients = app(Clients::class);
        $loadedEarlier = Client::query()->findOrFail($this->client->id);
        $clients->applySettings(Client::query()->findOrFail($this->client->id), ['claims' => ['work_email' => 'email']], actorId: self::OP);

        $clients->applySettings($loadedEarlier, ['claims' => ['team' => 'name']], actorId: self::OP);

        $this->assertSame(['team' => 'name', 'work_email' => 'email'], collect(Client::query()->findOrFail($this->client->id)->claim_map)->sortKeys()->all());
    }

    public function test_a_grant_taken_away_after_a_copy_was_loaded_stays_away_when_that_copy_turns_refresh_tokens_on(): void
    {
        $clients = app(Clients::class);
        $vendor = $this->registerApp('vendor', clientCredentials: true);
        $loadedEarlier = Client::query()->findOrFail($vendor->id);
        $clients->register(app(ClientRegistrations::class)->make(name: 'vendor', redirectUris: ['https://vendor.example/callback'], id: $vendor->id, secret: $this->secretOf('vendor')), self::OP);

        $clients->applySettings($loadedEarlier, ['refresh_tokens' => true], actorId: self::OP);

        $this->assertSame(['authorization_code', 'refresh_token'], Client::query()->findOrFail($vendor->id)->grant_types);
    }

    public function test_a_setting_refused_leaves_every_other_as_it_was_and_writes_nothing(): void
    {
        try {
            app(Clients::class)->applySettings($this->client, ['requestable' => true, 'first_party' => false, 'resources' => ['http://app.example/mcp']], actorId: self::OP);
            $this->fail('The resource was refused.');
        } catch (ValidationException $refusal) {
            $this->assertArrayHasKey('resources', $refusal->errors());
        }

        $client = Client::query()->findOrFail($this->client->id);
        $this->assertSame([false, true], [$client->requestable, $client->first_party]);
        $this->assertSame([], $this->rows());
    }

    public function test_settings_applied_now_sign_out_everyone_signed_in_to_the_client(): void
    {
        $this->host()->signIn(User::fixture('Ada'), 'low');
        $this->signInTo($this->client);

        $outcome = app(Clients::class)->applySettings($this->client, ['min_acr' => 'high'], applyNow: true, actorId: self::OP);

        $this->assertSame([$this->client->id => 1], $outcome['signed_out']);
    }

    public function test_a_stream_set_or_removed_is_one_row_and_one_a_client_makes_itself_is_nobodys_without_its_authorization_header(): void
    {
        $streams = app(Streams::class);
        $vendor = $this->registerApp('vendor', clientCredentials: true);
        DB::table(self::TABLE)->delete();

        $streams->setByOperator($this->client, Stream::POLL, null, self::OP);
        $streams->setSubjectFormat($this->client, Stream::ISS_SUB, self::OP);
        $streams->remove($this->client, self::OP);
        $streams->remove($this->client, self::OP);
        $streams->create($vendor, Stream::PUSH, 'https://vendor.example/ssf', 'Bearer vendor-push-secret', [Streams::SESSION_REVOKED]);

        $this->assertSame([
            [self::OP, 'stream_set', $this->client->id, ['delivery_method' => Stream::POLL, 'endpoint_url' => null, 'created_by' => 'operator']],
            [self::OP, 'stream_set', $this->client->id, ['subject_format' => 'iss_sub']],
            [self::OP, 'stream_removed', $this->client->id, []],
            [null, 'stream_set', $vendor->id, ['delivery_method' => Stream::PUSH, 'endpoint_url' => 'https://vendor.example/ssf', 'created_by' => 'receiver']],
        ], $this->rows(), 'Removing a stream that is gone already changes nothing.');
        $this->assertNoneOf(['vendor-push-secret']);
    }

    public function test_rotating_the_signing_keys_is_one_row_naming_the_key_now_current_the_one_retired_and_the_new_next(): void
    {
        [$current, $next] = $this->kids();

        app(SigningKeys::class)->rotate(self::OP);

        $this->assertSame([
            [self::OP, 'signing_key_rotated', null, ['kid' => $next, 'retired_kid' => $current, 'next_kid' => $this->kids()[1]]],
        ], $this->rows());
    }

    public function test_revoking_the_current_key_is_exactly_one_row_naming_the_key_promoted_in_its_place(): void
    {
        [$current, $next] = $this->kids();

        app(SigningKeys::class)->revoke($current, self::OP);

        $this->assertSame($next, $this->kids()[0]);
        $this->assertSame([
            [self::OP, 'signing_key_revoked', null, ['kid' => $current, 'state' => 'current', 'promoted_kid' => $next, 'next_kid' => $this->kids()[1]]],
        ], $this->rows());
    }

    public function test_revoking_the_next_or_a_retired_key_is_one_row_with_the_next_key_made_in_its_place(): void
    {
        $keys = app(SigningKeys::class);
        [$current, $next] = $this->kids();
        $keys->rotate();
        DB::table(self::TABLE)->delete();

        $keys->revoke($current, self::OP);
        $newNext = $this->kids()[1];
        $keys->revoke($newNext, null);

        $this->assertSame([
            [self::OP, 'signing_key_revoked', null, ['kid' => $current, 'state' => 'retired']],
            [null, 'signing_key_revoked', null, ['kid' => $newNext, 'state' => 'next', 'next_kid' => $this->kids()[1]]],
        ], $this->rows());
        $this->assertSame($next, $this->kids()[0]);
    }

    public function test_a_signal_sender_saved_or_removed_is_one_row_naming_its_issuer_and_the_settings_given(): void
    {
        $senders = app(Senders::class);

        $senders->save('https://vendor.example', ['jwks_uri' => 'https://vendor.example/jwks', 'event_types' => ['https://schemas.openid.net/secevent/risc/event-type/credential-compromise']], self::OP);
        $senders->save('https://app.example', ['jwks_uri' => 'https://app.example/jwks', 'client_id' => $this->client->id], self::OP);
        $senders->remove('https://vendor.example', null);

        $this->assertSame([
            [self::OP, 'signal_sender_saved', null, ['issuer' => 'https://vendor.example', 'settings' => ['jwks_uri', 'event_types']]],
            [self::OP, 'signal_sender_saved', $this->client->id, ['issuer' => 'https://app.example', 'settings' => ['jwks_uri', 'client_id']]],
            [null, 'signal_sender_removed', null, ['issuer' => 'https://vendor.example']],
        ], $this->rows());
    }

    public function test_a_groups_settings_apply_together_by_the_one_actor_and_a_level_refused_makes_nothing(): void
    {
        $groups = app(Groups::class);

        try {
            $groups->applySettings('staff', ['display_name' => 'Staff', 'min_acr' => 'unheard-of'], actorId: self::OP, create: true);
            $this->fail('The level was refused.');
        } catch (ValidationException) {
        }

        $this->assertSame([], $groups->all()->all());

        $made = $groups->applySettings('staff', ['display_name' => 'Staff', 'min_acr' => 'high'], actorId: self::OP, create: true);
        $renamed = $groups->applySettings('staff', ['display_name' => 'All staff'], actorId: self::OP);

        $this->assertSame(['Staff', 'high', []], [$made['group']->display_name, $made['group']->min_acr, $made['signed_out']]);
        $this->assertSame('All staff', $renamed['group']->display_name);
        $this->assertSame([[self::OP, 'group_created'], [self::OP, 'group_minimum_set'], [self::OP, 'group_renamed']], array_map(fn (array $row) => array_slice($row, 0, 2), $this->rows()));
    }

    public function test_a_groups_minimum_applied_now_signs_its_members_out_once_it_is_set(): void
    {
        $ada = User::fixture('Ada');
        app(Groups::class)->create('staff', null, null);
        app(Members::class)->add('staff', $ada->email, null, null);
        $this->host()->signIn($ada, 'low');
        $this->signInTo($this->client);

        $applied = app(Groups::class)->applySettings('staff', ['min_acr' => 'high'], applyNow: true, actorId: self::OP);

        $this->assertSame([$this->client->id => 1], $applied['signed_out']);
    }

    /** @return list<array{0: ?string, 1: string, 2: ?string, 3: array<string, mixed>}> each row's actor, action, client and details, oldest first */
    private function rows(): array
    {
        return array_values(DB::table(self::TABLE)->orderBy('id')->get()->map(fn (object $row) => [
            $row->actor_id,
            $row->action,
            $row->client_id,
            json_decode((string) $row->details, true),
        ])->all());
    }

    /**
     * Rows one transaction wrote, which Laravel hands its listeners a nested
     * transaction's first, so their IDs needn't follow the order they were made in.
     *
     * @param  list<array{0: ?string, 1: string, 2: ?string, 3: array<string, mixed>}>  $expected
     */
    private function assertRowsInAnyOrder(array $expected): void
    {
        $sorted = function (array $rows): array {
            usort($rows, fn (array $a, array $b) => strcmp(serialize($a), serialize($b)));

            return $rows;
        };

        $this->assertSame($sorted($expected), $sorted($this->rows()));
    }

    /** @return array{0: string, 1: string} the current key's kid and the next one's */
    private function kids(): array
    {
        $kid = fn (SigningKeyState $state) => (string) SigningKey::query()->where('state', $state)->value('kid');

        return [$kid(SigningKeyState::Current), $kid(SigningKeyState::Next)];
    }

    /** @param  list<string>  $secrets */
    private function assertNoneOf(array $secrets): void
    {
        $table = (string) json_encode(DB::table(self::TABLE)->get()->all(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $table);
        }
    }
}

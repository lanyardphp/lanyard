<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "Apply now" for a raised minimum level: --apply-now on
 * lanyard:client-settings and lanyard:group, and lanyard:apply-minimum, sign
 * those the minimum holds out of each app they have signed in to, whatever
 * their session's level: their tokens there revoked, one logout token for each
 * of their IdP sessions there, a minimum.raised event, and every IdP session
 * left on. Without it, a new minimum signs nobody out.
 *
 * @phpstan-type SignIn array{access_token: string, sid: string, client: Client}
 */
final class ApplyNowTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string KEPT_SIGNED_IN = 'each keeps their IdP session and meets the new minimum at their next sign in there.';

    private Client $appA;

    private Client $appB;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->appA = $this->registerApp('app-a');
        $this->appB = $this->registerApp('app-b');
        app(Groups::class)->create('devs', null, null);
    }

    /**
     * Ada, signed in to app A in two browsers at the host's strongest level,
     * and Bob, at its weakest, are signed out of app A; Ada stays signed in
     * to app B, and Cy, who never signed in, is told nothing.
     */
    public function test_a_client_minimum_applied_now_signs_everyone_signed_in_to_the_client_out_of_it_alone(): void
    {
        $ada = User::fixture('Ada');
        User::fixture('Cy');
        [$adaAtA, $adaAtB] = $this->signIn($ada, 'high', $this->appA, $this->appB);
        $adaAtAElsewhere = $this->signIn($ada, 'high', $this->appA)[0];
        $bobAtA = $this->signIn(User::fixture('Bob'), 'low', $this->appA)[0];

        $this->assertSame([0, [
            'INFO  Everyone may use "app-a".',
            'Signing in to "app-a" takes at least high, from each person\'s next sign in.',
            'Signed 2 people out of "app-a": '.self::KEPT_SIGNED_IN,
        ]], $this->runCommand('lanyard:client-settings', ['client-id' => $this->appA->id, '--min-acr' => 'high', '--apply-now' => true]));

        $this->assertSame('high', $this->appA->refresh()->min_acr);
        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Bob', 'app-a']], $this->minimumRaised());
        $this->assertSignedOutOf([$adaAtA, $adaAtAElsewhere, $bobAtA], kept: [$adaAtB]);
    }

    /**
     * Ada and Dee are in devs, Dee until ten minutes ago; Bob is in ops, and
     * Cy never signed in. Ada alone is signed out, of both apps.
     */
    public function test_a_group_minimum_applied_now_signs_each_member_out_of_every_client_they_have_signed_in_to(): void
    {
        $this->freezeSecond();
        $ada = $this->member('Ada');
        $this->member('Cy');
        $dee = User::fixture('Dee');
        app(Members::class)->add('devs', $dee->email, '+10 minutes', null);
        [$adaAtA, $adaAtB] = $this->signIn($ada, 'high', $this->appA, $this->appB);
        $bob = User::fixture('Bob');
        app(Groups::class)->create('ops', null, null);
        app(Members::class)->add('ops', $bob->email, null, null);
        $bobAtA = $this->signIn($bob, 'low', $this->appA)[0];
        $deeAtA = $this->signIn($dee, 'low', $this->appA)[0];
        $this->travel(10)->minutes();

        $this->assertSame([0, [
            'Members of "devs" sign in to every app at high or above, from their next sign in.',
            'Signed 1 person out of "app-a": '.self::KEPT_SIGNED_IN,
            'Signed 1 person out of "app-b": '.self::KEPT_SIGNED_IN,
        ]], $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'devs', '--min-acr' => 'high', '--apply-now' => true]));

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Ada', 'app-b']], $this->minimumRaised());
        $this->assertSignedOutOf([$adaAtA, $adaAtB], kept: [$bobAtA, $deeAtA]);
    }

    public function test_the_apps_it_signed_people_out_of_are_named_as_data(): void
    {
        $this->signIn(User::fixture('Ada'), 'high', $this->appA);
        $this->appA->forceFill(['name' => "<fg=red>app</>\r-a"])->save();
        config(['lanyard.minimum_acr' => 'high']);

        $this->assertContains('Signed 1 person out of "<fg=red>app</>\u{000D}-a": '.self::KEPT_SIGNED_IN, $this->runCommand('lanyard:apply-minimum')[1]);
    }

    public function test_the_providers_minimum_applied_now_signs_everyone_out_of_every_client_they_have_signed_in_to(): void
    {
        [$adaAtA, $adaAtB] = $this->signIn(User::fixture('Ada'), 'high', $this->appA, $this->appB);
        $bobAtB = $this->signIn(User::fixture('Bob'), 'low', $this->appB)[0];
        config(['lanyard.minimum_acr' => 'high']);

        $this->assertSame([0, [
            'Everyone signs in to every app at high or above (lanyard.minimum_acr).',
            'Signed 1 person out of "app-a": '.self::KEPT_SIGNED_IN,
            'Signed 2 people out of "app-b": '.self::KEPT_SIGNED_IN,
        ]], $this->runCommand('lanyard:apply-minimum'));

        $this->assertEqualsCanonicalizing([['Ada', 'app-a'], ['Ada', 'app-b'], ['Bob', 'app-b']], $this->minimumRaised());
        $this->assertSignedOutOf([$adaAtA, $adaAtB, $bobAtB], kept: []);
    }

    /**
     * Apply now locks each client for update before it reads who to sign
     * out of it and revokes their tokens, as a removal does: unlocked,
     * PostgreSQL's update doesn't see the tokens a refresh under way stores
     * after the update began, and they stay live. lanyard:client-settings,
     * which reads in its transaction first, locks its client before that,
     * so MySQL's repeatable read takes its snapshot after the lock;
     * lanyard:group commits the new minimum before it locks anything, so
     * no client is held locked for the whole command. Run on every
     * database: the order shows on SQLite too, the locks themselves on
     * PostgreSQL and MySQL only.
     *
     * @param  array<string, mixed>  $parameters  'app-a' for app A's client ID
     * @param  list<'appA'|'appB'>  $apps  the apps it signs out of
     */
    #[DataProvider('applyNowCommands')]
    public function test_apply_now_locks_each_client_before_it_reads_who_to_sign_out_of_it(string $command, array $parameters, array $apps, bool $locksFirst): void
    {
        $ada = $this->member('Ada');
        $this->signIn($ada, 'high', $this->appA, $this->appB);
        config(['lanyard.minimum_acr' => 'high']);
        $outside = DB::transactionLevel();
        $timeline = [];
        DB::listen(function (QueryExecuted $query) use (&$timeline) {
            $timeline[] = ['sql' => str_replace(['"', '`'], '', strtolower($query->sql)), 'bindings' => $query->bindings, 'level' => $query->connection->transactionLevel()];
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $commit) use (&$timeline, $outside) {
            if ($commit->connection->transactionLevel() === $outside) {
                $timeline[] = ['sql' => 'commit', 'bindings' => [], 'level' => $outside];
            }
        });

        $this->assertSame(0, $this->runCommand($command, array_map(fn (mixed $value) => $value === 'app-a' ? $this->appA->id : $value, $parameters))[0]);

        $locks = match (DB::connection()->getDriverName()) {
            'pgsql', 'mysql', 'mariadb' => ' for update',
            default => '',
        };
        $isLock = fn (array $query) => str_starts_with($query['sql'], 'select') && str_contains($query['sql'], ' from lanyard_clients ') && str_ends_with($query['sql'], $locks);
        $inside = array_values(array_filter($timeline, fn (array $query) => $query['level'] > $outside));

        if ($locksFirst) {
            $this->assertTrue($isLock($inside[0]), "{$command} locks the clients before its transaction reads anything: ".$inside[0]['sql']);
        }

        if ($command === 'lanyard:group') {
            $raised = $this->firstIndex($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_groups set min_acr'));
            $committed = $this->firstIndex($timeline, fn (array $query) => $query['sql'] === 'commit');
            $locked = $this->firstIndex($timeline, fn (array $query) => $query['level'] > $outside && $isLock($query));
            $this->assertTrue($raised < $committed && $committed < $locked, 'The new minimum commits before any client is locked.');
        }

        foreach (array_map(fn (string $app) => $this->{$app}, $apps) as $client) {
            $read = $this->firstIndex($timeline, fn (array $query) => str_contains($query['sql'], 'from lanyard_grants where client_id = ?') && in_array($client->id, $query['bindings'], true));
            $revoked = $this->firstIndex($timeline, fn (array $query) => str_starts_with($query['sql'], 'update lanyard_access_tokens') && in_array($client->id, $query['bindings'], true));
            $locked = $this->firstIndex($timeline, fn (array $query) => $query['level'] > $outside && $isLock($query) && str_contains($query['sql'], 'where lanyard_clients.id = ?') && $query['bindings'] === [$client->id]);
            $this->assertTrue($locked < $read && $read < $revoked, "{$command} locks {$client->name}, in a transaction, before it reads who to sign out of it and revokes their tokens.");
        }
    }

    /** @return array<string, array{string, array<string, mixed>, list<'appA'|'appB'>, bool}> */
    public static function applyNowCommands(): array
    {
        return [
            'a client minimum' => ['lanyard:client-settings', ['client-id' => 'app-a', '--min-acr' => 'high', '--apply-now' => true], ['appA'], true],
            'a group minimum' => ['lanyard:group', ['action' => 'update', 'name' => 'devs', '--min-acr' => 'high', '--apply-now' => true], ['appA', 'appB'], false],
            'the provider\'s minimum' => ['lanyard:apply-minimum', [], ['appA', 'appB'], false],
        ];
    }

    /**
     * A code issued below the new minimum before it was applied now buys no
     * tokens after it, so the person comes back through the minimum; a code
     * the minimum doesn't hold still does. Ada is in devs and asked for app
     * A; Bob is in no group and asked for app B.
     *
     * @param  'a client minimum'|'a group minimum'|'the provider\'s minimum'  $scope
     */
    #[DataProvider('scopes')]
    public function test_a_code_issued_before_a_minimum_is_applied_now_buys_nothing_after_it(string $scope, bool $bobsCodeHeld): void
    {
        $this->host()->signIn($this->member('Ada'), 'low');
        $adasCode = $this->codeFor($this->appA);
        $this->host()->signIn(User::fixture('Bob'), 'low');
        $bobsCode = $this->codeFor($this->appB);
        config(['lanyard.minimum_acr' => $scope === 'the provider\'s minimum' ? 'high' : null]);

        [$exitCode] = match ($scope) {
            'a client minimum' => $this->runCommand('lanyard:client-settings', ['client-id' => $this->appA->id, '--min-acr' => 'high', '--apply-now' => true]),
            'a group minimum' => $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'devs', '--min-acr' => 'high', '--apply-now' => true]),
            'the provider\'s minimum' => $this->runCommand('lanyard:apply-minimum'),
        };
        $this->assertSame(0, $exitCode);

        $this->redeem($this->appA, $adasCode)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        if ($bobsCodeHeld) {
            $this->redeem($this->appB, $bobsCode)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        } else {
            $this->redeem($this->appB, $bobsCode)->assertOk();
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function scopes(): array
    {
        return [
            'a client minimum' => ['a client minimum', false],
            'a group minimum' => ['a group minimum', false],
            'the provider\'s minimum' => ['the provider\'s minimum', true],
        ];
    }

    public function test_without_apply_now_a_new_minimum_signs_nobody_out(): void
    {
        $ada = $this->member('Ada');
        [$adaAtA, $adaAtB] = $this->signIn($ada, 'low', $this->appA, $this->appB);

        $this->assertSame(0, $this->runCommand('lanyard:client-settings', ['client-id' => $this->appA->id, '--min-acr' => 'high'])[0]);
        $this->assertSame(0, $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'devs', '--min-acr' => 'high'])[0]);

        $this->assertSame([], $this->minimumRaised());
        $this->assertSignedOutOf([], kept: [$adaAtA, $adaAtB]);
    }

    public function test_a_minimum_applied_now_that_holds_nobody_signed_in_says_so(): void
    {
        $adaAtA = $this->signIn(User::fixture('Ada'), 'low', $this->appA)[0];

        $this->assertSame([0, [
            'INFO  Group "qa" (qa) is ready.',
            'Members of "qa" sign in to every app at high or above, from their next sign in.',
            'Nobody it holds has signed in to an app, so nobody was signed out.',
        ]], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'qa', '--min-acr' => 'high', '--apply-now' => true]));

        $this->assertSame([], $this->minimumRaised());
        $this->assertSignedOutOf([], kept: [$adaAtA]);
    }

    public function test_more_than_a_thousand_grants_are_each_signed_out_once(): void
    {
        config(['lanyard.minimum_acr' => 'high']);
        $userIds = array_map(fn (int $n) => "person-{$n}", range(1, 1001));

        foreach (array_chunk($userIds, 250) as $chunk) {
            DB::table('lanyard_grants')->insert(array_map(fn (string $userId) => ['user_id' => $userId, 'client_id' => $this->appA->id, 'sub' => "sub-{$userId}"], $chunk));
        }

        DB::table('lanyard_grants')->insert(['user_id' => 'person-1', 'client_id' => $this->appB->id, 'sub' => 'sub-person-1']);

        $this->assertSame([0, [
            'Everyone signs in to every app at high or above (lanyard.minimum_acr).',
            'Signed 1001 people out of "app-a": '.self::KEPT_SIGNED_IN,
            'Signed 1 person out of "app-b": '.self::KEPT_SIGNED_IN,
        ]], $this->runCommand('lanyard:apply-minimum'));

        $raised = DB::table('lanyard_security_events')->where('type', SecurityEvents::MINIMUM_RAISED)->get();
        $this->assertEqualsCanonicalizing(
            [...array_map(fn (string $userId) => [$userId, $this->appA->id], $userIds), ['person-1', $this->appB->id]],
            $raised->map(fn (object $event) => [$event->user_id, $event->client_id])->all(),
        );
    }

    public function test_every_line_client_settings_prints_names_the_client_as_data(): void
    {
        $appC = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app-c',
            redirectUris: ['https://app-c.example/callback'],
            scopes: ['openid', 'profile'],
            secret: $this->secretOf('app-c'),
            access: ClientAccess::Everyone,
        ));
        $this->signIn(User::fixture('Ada'), 'low', $appC);
        $appC->forceFill(['name' => "<fg=red>app</>\u{2028}c\e[8m"])->save();

        [$exitCode, $lines] = $this->runCommand('lanyard:client-settings', [
            'client-id' => $appC->id,
            '--access' => 'devs',
            '--requestable' => true,
            '--min-acr' => 'high',
            '--apply-now' => true,
            '--claim' => ['full_name=name'],
            '--claim-groups' => 'devs',
            '--initiate-login-uri' => 'https://app-c.example/login',
            '--refresh-tokens' => true,
            '--resource' => ['https://app-c.example/mcp'],
            '--third-party' => true,
        ]);

        $app = '"<fg=red>app</>\u{2028}c\u{001B}[8m"';
        $this->assertSame([0, [
            "INFO  Only those assigned to {$app} may use it (lanyard:assign list {$appC->id}).",
            "Signing in to {$app} takes at least high, from each person's next sign in.",
            "With the profile scope, {$app} gets full_name (name).",
            "With the groups scope, {$app} learns which of devs each person is in.",
            "WARN  {$app} isn't registered for the groups scope, so it gets no groups claim (lanyard:client --scope).",
            "The launcher signs those who may use {$app} in at https://app-c.example/login.",
            "{$app} gets a refresh token with each sign in: each works once, and none outlives the person's session.",
            "Agents may ask for tokens bound to https://app-c.example/mcp (scope mcp:use); only {$app} gets to know who each is for.",
            "{$app} is third party: each person is asked to consent before it gets anything, and again for anything more.",
            "Signed 1 person out of {$app}: ".self::KEPT_SIGNED_IN,
            "WARN  {$app} has no back-channel logout URI (lanyard:client --backchannel-logout-uri): only their tokens there were revoked, and they stay signed in to it until its own session ends.",
            "1 person who has signed in to {$app} loses access.",
            "Those it doesn't admit may ask to use {$app} (lanyard:access-requests list).",
            "WARN  Nobody can sign in to {$app} yet: assign a group or a person to it (lanyard:assign), or open it to everyone (--access=everyone).",
            "WARN  {$app} has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone's access can only revoke their tokens, and they stay signed in to it until its own session ends.",
        ]], [$exitCode, $lines]);
    }

    public function test_where_a_client_has_no_back_channel_logout_uri_it_says_only_tokens_were_revoked(): void
    {
        $appC = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app-c',
            redirectUris: ['https://app-c.example/callback'],
            secret: $this->secretOf('app-c'),
            access: null,
        ));
        app(Clients::class)->setMinimumAcr($appC, 'high', null);
        DB::table('lanyard_grants')->insert(['user_id' => 'person-1', 'client_id' => $appC->id, 'sub' => 'sub-person-1']);

        [, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => $appC->id, '--min-acr' => 'high', '--apply-now' => true]);

        $this->assertContains('Signed 1 person out of "app-c": '.self::KEPT_SIGNED_IN, $lines);
        $this->assertContains('WARN  "app-c" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): only their tokens there were revoked, and they stay signed in to it until its own session ends.', $lines);
    }

    public function test_where_a_stream_sends_session_revoked_it_doesnt_say_only_tokens_were_revoked(): void
    {
        $appC = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app-c',
            redirectUris: ['https://app-c.example/callback'],
            secret: $this->secretOf('app-c'),
            access: null,
        ));
        app(Streams::class)->setByOperator($appC, Stream::POLL, null);
        app(Clients::class)->setMinimumAcr($appC, 'high', null);
        DB::table('lanyard_grants')->insert(['user_id' => 'person-1', 'client_id' => $appC->id, 'sub' => 'sub-person-1']);

        [, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => $appC->id, '--min-acr' => 'high', '--apply-now' => true]);

        $this->assertContains('Signed 1 person out of "app-c": '.self::KEPT_SIGNED_IN, $lines);
        $this->assertSame([], preg_grep('/back-channel/', $lines));
    }

    /**
     * Each refused, nobody is signed out, and a setting given with it isn't
     * changed.
     *
     * @param  array<string, mixed>  $parameters  with ":app-a" for app A's ID
     * @param  array<string, mixed>  $config
     * @param  list<string>  $errors
     */
    #[DataProvider('refusals')]
    public function test_apply_now_without_a_minimum_to_apply_is_refused_and_signs_nobody_out(string $command, array $parameters, array $config, array $errors): void
    {
        $adaAtA = $this->signIn($this->member('Ada'), 'low', $this->appA)[0];
        config($config);
        $parameters = array_map(fn (mixed $value) => $value === ':app-a' ? $this->appA->id : $value, $parameters);

        $this->assertSame([1, $errors], $this->runCommand($command, $parameters));

        $this->assertSame([], $this->minimumRaised());
        $this->assertSignedOutOf([], kept: [$adaAtA]);
        $this->assertSame([null, null, 'devs'], [$this->appA->refresh()->min_acr, app(Groups::class)->named('devs', 'name')->min_acr, app(Groups::class)->named('devs', 'name')->display_name]);
    }

    /** @return array<string, array{string, array<string, mixed>, array<string, mixed>, list<string>}> */
    public static function refusals(): array
    {
        $withoutMinimum = ['ERROR  --apply-now signs people out to meet a minimum level given with it: give the level with --min-acr.'];
        $undeclared = fn (string $where) => ["ERROR  A minimum level ({$where}) is one of the levels this provider declares (low, high), not \"aal2\"."];

        return [
            'a client without --min-acr' => ['lanyard:client-settings', ['client-id' => ':app-a', '--apply-now' => true], [], $withoutMinimum],
            'a client with --min-acr=none' => ['lanyard:client-settings', ['client-id' => ':app-a', '--min-acr' => 'none', '--apply-now' => true], [], $withoutMinimum],
            'a client with a level the host doesn\'t declare' => ['lanyard:client-settings', ['client-id' => ':app-a', '--min-acr' => 'aal2', '--apply-now' => true], [], $undeclared('--min-acr')],
            'a group without --min-acr' => ['lanyard:group', ['action' => 'update', 'name' => 'devs', '--display-name' => 'Developers', '--apply-now' => true], [], $withoutMinimum],
            'a group with --min-acr=none' => ['lanyard:group', ['action' => 'update', 'name' => 'devs', '--min-acr' => 'none', '--apply-now' => true], [], $withoutMinimum],
            'a group with a level the host doesn\'t declare' => ['lanyard:group', ['action' => 'update', 'name' => 'devs', '--min-acr' => 'aal2', '--apply-now' => true], [], $undeclared('--min-acr')],
            'the provider without a minimum' => ['lanyard:apply-minimum', [], [], ['ERROR  There is no minimum level to apply: set lanyard.minimum_acr (LANYARD_MINIMUM_ACR) first.']],
            'the provider with a level the host doesn\'t declare' => ['lanyard:apply-minimum', [], ['lanyard.minimum_acr' => 'aal2'], $undeclared('lanyard.minimum_acr')],
        ];
    }

    /**
     * Signed in to these apps at this level, in a browser and IdP session
     * of their own.
     *
     * @return list<SignIn>
     */
    private function signIn(User $user, string $acr, Client ...$clients): array
    {
        $this->host()->signIn($user, $acr);

        return array_map(fn (Client $client) => [...$this->signInTo($client), 'client' => $client], array_values($clients));
    }

    /**
     * @param  list<array{sql: string, bindings: array<mixed>, level: int}>  $timeline
     * @param  Closure(array{sql: string, bindings: array<mixed>, level: int}): bool  $matches
     */
    private function firstIndex(array $timeline, Closure $matches): int
    {
        foreach ($timeline as $index => $query) {
            if ($matches($query)) {
                return $index;
            }
        }

        $this->fail('No such query among: '.implode("\n", array_column($timeline, 'sql')));
    }

    private function member(string $name): User
    {
        $person = User::fixture($name);
        app(Members::class)->add('devs', $person->email, null, null);

        return $person;
    }

    /** @return list<array{string, string}> the person and the app each minimum.raised event names, by name */
    private function minimumRaised(): array
    {
        $people = User::query()->pluck('name', 'id');
        $apps = Client::query()->pluck('name', 'id');

        return array_values(DB::table('lanyard_security_events')->where('type', SecurityEvents::MINIMUM_RAISED)->get()
            ->map(fn (object $event) => [(string) $people[$event->user_id], (string) $apps[$event->client_id]])
            ->all());
    }

    /**
     * Signed out of exactly these: one logout token for each, to its app
     * alone, and its access token revoked. The kept ones' tokens work, no
     * other kind of event was recorded, and every IdP session goes on.
     *
     * @param  list<SignIn>  $signedOut
     * @param  list<SignIn>  $kept
     */
    private function assertSignedOutOf(array $signedOut, array $kept): void
    {
        $sent = [];

        foreach ([$this->appA, $this->appB] as $client) {
            foreach ($this->logoutTokenSids($client) as $sid) {
                $sent[] = [$client->name, $sid];
            }
        }

        $this->assertEqualsCanonicalizing(array_map(fn (array $signIn) => [$signIn['client']->name, $signIn['sid']], $signedOut), $sent, 'One logout token per session, to that app alone.');

        foreach ($signedOut as $signIn) {
            $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        }

        foreach ($kept as $signIn) {
            $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        }

        $this->assertSame(0, DB::table('lanyard_security_events')->where('type', '!=', SecurityEvents::MINIMUM_RAISED)->count(), 'No other kind of event.');
        $this->assertSame(0, DB::table('lanyard_sessions')->whereNotNull('ended_at')->count(), 'Every IdP session goes on.');
    }
}

<?php

namespace Lanyard\Directory\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Lanyard\Access\Members;
use Lanyard\Directory\Events\DirectoryCalled;
use Lanyard\Directory\Notifications\DirectoryInvitation;
use Lanyard\Directory\Tests\Fixtures\UnnotifiableUser;
use Lanyard\Directory\Tests\Fixtures\User;
use Lanyard\Directory\Tests\TestCase;
use Lanyard\Directory\Tests\UsesTheDirectory;
use Lanyard\Models\Client;

/** Invites: always 202, so a client learns nothing about who has an account, and only to the client's own links. */
final class InvitesTest extends TestCase
{
    use UsesTheDirectory;

    private Client $shop;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->shop = $this->registerApp('shop');
        $this->bob = User::fixture('Bob Example', 'bob@example.test');
    }

    public function test_an_invite_is_answered_the_same_way_whether_or_not_the_address_has_an_account(): void
    {
        $known = $this->invite($this->shop, 'Bob@Example.test', 'https://shop.example/invites/1');
        $unknown = $this->invite($this->shop, 'nobody@example.test', 'https://shop.example/invites/2');

        $known->assertStatus(202)->assertHeader('Cache-Control', 'no-store, private');
        $unknown->assertStatus(202);
        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->assertSame($known->headers->get('Cache-Control'), $unknown->headers->get('Cache-Control'));
    }

    public function test_an_account_holder_is_sent_the_apps_own_link(): void
    {
        $this->invite($this->shop, 'Bob@Example.test', 'https://shop.example/invites/1');

        Notification::assertSentTo($this->bob, DirectoryInvitation::class, fn (DirectoryInvitation $invitation) => $invitation->hasAccount
            && $invitation->url === 'https://shop.example/invites/1'
            && $invitation->clientName === 'shop');
    }

    public function test_an_account_holder_a_host_cant_notify_is_emailed_the_apps_own_link(): void
    {
        config(['auth.providers.users.model' => UnnotifiableUser::class]);

        $this->invite($this->shop, 'bob@example.test', 'https://shop.example/invites/1');

        Notification::assertSentOnDemand(DirectoryInvitation::class, fn (DirectoryInvitation $invitation, array $channels, AnonymousNotifiable $notifiable) => $invitation->hasAccount
            && $invitation->url === 'https://shop.example/invites/1'
            && $notifiable->routes['mail'] === 'bob@example.test');
    }

    public function test_anyone_else_is_sent_a_signed_link_by_way_of_registering(): void
    {
        $this->invite($this->shop, 'nobody@example.test', 'https://shop.example/invites/1');

        Notification::assertSentTo(new AnonymousNotifiable, DirectoryInvitation::class, function (DirectoryInvitation $invitation, array $channels, AnonymousNotifiable $notifiable) {
            return $notifiable->routes['mail'] === 'nobody@example.test'
                && ! $invitation->hasAccount
                && str_starts_with($invitation->url, route('lanyard.directory.invitation').'?')
                && str_contains($invitation->url, 'signature=');
        });
    }

    public function test_an_invite_link_has_to_point_at_one_of_the_clients_own_origins(): void
    {
        foreach (['https://evil.example/invites/1', 'https://forum.example/invites/1', 'https://shop.example:8443/invites/1', 'http://shop.example/invites/1'] as $url) {
            $this->invite($this->shop, 'bob@example.test', $url)
                ->assertStatus(422)
                ->assertJsonPath('errors', [['field' => 'invite_url', 'code' => 'own_origin', 'detail' => 'The invite link has to point at one of the app\'s own redirect origins.']]);
        }

        $this->invite($this->shop, 'bob@example.test', 'javascript:alert(1)')->assertStatus(422)->assertJsonPath('errors.0.code', 'url');

        Notification::assertNothingSent();
        $this->invite($this->shop, 'bob@example.test', 'https://SHOP.example:443/other/path')->assertStatus(202);
    }

    public function test_an_invalid_invite_names_every_invalid_field(): void
    {
        $this->invite($this->shop, 'not-an-address', '')
            ->assertStatus(422)
            ->assertJsonPath('detail', 'The request has 2 invalid fields.')
            ->assertJsonPath('errors.*.field', ['email', 'invite_url'])
            ->assertJsonPath('errors.*.code', ['email', 'required']);
    }

    public function test_one_address_gets_only_a_few_invitations_an_hour_from_a_client(): void
    {
        Event::fake([DirectoryCalled::class]);

        foreach (range(1, 7) as $attempt) {
            $this->invite($this->shop, 'nobody@example.test', "https://shop.example/invites/{$attempt}")->assertStatus(202);
        }
        $this->invite($this->registerApp('forum'), 'nobody@example.test', 'https://forum.example/invites/1')->assertStatus(202);

        Notification::assertSentOnDemandTimes(DirectoryInvitation::class, 6);
        Event::assertDispatchedTimes(DirectoryCalled::class, 8);
        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->clientId === $this->shop->id
            && $call->action === 'invite'
            && $call->meta === ['email' => 'nobody@example.test', 'sent' => false]);
    }

    public function test_every_invite_is_announced_with_the_address_and_whether_it_was_sent(): void
    {
        Event::fake([DirectoryCalled::class]);

        $this->invite($this->shop, 'Nobody@Example.test', 'https://shop.example/invites/1');

        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->clientName === 'shop'
            && $call->action === 'invite'
            && $call->meta === ['email' => 'nobody@example.test', 'sent' => true]);
    }

    /** After the answer, as the email: the account it looks up for the log then costs no time a client could measure. */
    public function test_an_invite_is_announced_after_the_answer(): void
    {
        Event::fake([DirectoryCalled::class]);
        $announcedBeforeTheAnswer = null;
        Event::listen(RequestHandled::class, function () use (&$announcedBeforeTheAnswer) {
            $announcedBeforeTheAnswer = Event::dispatched(DirectoryCalled::class)->isNotEmpty();
        });

        $this->invite($this->shop, 'Bob@Example.test', 'https://shop.example/invites/1')->assertStatus(202);

        $this->assertFalse($announcedBeforeTheAnswer);
        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->userId === (string) $this->bob->getKey());
    }

    public function test_an_account_holder_who_may_use_the_app_is_sent_the_invite(): void
    {
        Event::fake([DirectoryCalled::class]);
        $this->admitOnlyMembersOf($this->shop, 'staff');
        app(Members::class)->add('staff', 'bob@example.test', null, null);

        $this->invite($this->shop, 'bob@example.test', 'https://shop.example/invites/1')->assertStatus(202);

        Notification::assertSentTo($this->bob, DirectoryInvitation::class, fn (DirectoryInvitation $invitation) => $invitation->hasAccount);
        $this->assertInviteAnnounced('bob@example.test', sent: true, userId: (string) $this->bob->getKey());
    }

    public function test_an_account_holder_without_access_is_sent_nothing_and_still_answered_202(): void
    {
        Event::fake([DirectoryCalled::class]);
        $this->admitOnlyMembersOf($this->shop, 'staff');

        $this->invite($this->shop, 'bob@example.test', 'https://shop.example/invites/1')
            ->assertStatus(202)
            ->assertExactJson(['status' => 'accepted']);

        Notification::assertNothingSent();
        $this->assertInviteAnnounced('bob@example.test', sent: false, userId: (string) $this->bob->getKey());
    }

    /** A new account would have no group yet, so it couldn't sign in. */
    public function test_a_new_address_is_sent_nothing_by_an_app_open_only_to_those_assigned_and_still_answered_202(): void
    {
        Event::fake([DirectoryCalled::class]);
        $this->admitOnlyMembersOf($this->shop, 'staff');

        $this->invite($this->shop, 'nobody@example.test', 'https://shop.example/invites/1')
            ->assertStatus(202)
            ->assertExactJson(['status' => 'accepted']);

        Notification::assertNothingSent();
        $this->assertInviteAnnounced('nobody@example.test', sent: false, userId: null);
    }

    public function test_a_new_address_is_sent_the_invite_by_an_app_open_to_everyone(): void
    {
        Event::fake([DirectoryCalled::class]);

        $this->invite($this->shop, 'nobody@example.test', 'https://shop.example/invites/1')->assertStatus(202);

        Notification::assertSentOnDemand(DirectoryInvitation::class, fn (DirectoryInvitation $invitation, array $channels, AnonymousNotifiable $notifiable) => ! $invitation->hasAccount
            && $notifiable->routes['mail'] === 'nobody@example.test');
        $this->assertInviteAnnounced('nobody@example.test', sent: true, userId: null);
    }

    /** As whose address it is: whether they may use the app costs no time before the answer, so the 202 tells a client neither. */
    public function test_access_is_decided_after_the_answer(): void
    {
        $this->admitOnlyMembersOf($this->shop, 'staff');
        [$withoutAccessBefore, $withoutAccessAfter] = $this->queriesAroundTheAnswer('bob@example.test');
        [$newAddressBefore] = $this->queriesAroundTheAnswer('nobody@example.test');
        app(Members::class)->add('staff', 'bob@example.test', null, null);
        [$withAccessBefore, $withAccessAfter] = $this->queriesAroundTheAnswer('bob@example.test');

        $this->assertSame($withAccessBefore, $withoutAccessBefore);
        $this->assertSame($withAccessBefore, $newAddressBefore);
        $this->assertSame([], self::readingAccess($withAccessBefore));
        $this->assertNotSame([], self::readingAccess($withoutAccessAfter));
        $this->assertNotSame([], self::readingAccess($withAccessAfter));
    }

    /** For a host's log: the entry is then the person's (lanyard/keyring), and the answer is the same 202 either way. */
    public function test_an_invite_names_the_account_its_address_belongs_to(): void
    {
        Event::fake([DirectoryCalled::class]);

        $this->invite($this->shop, 'Bob@Example.test', 'https://shop.example/invites/1')->assertStatus(202);
        $this->invite($this->shop, 'nobody@example.test', 'https://shop.example/invites/2')->assertStatus(202);

        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->meta['email'] === 'bob@example.test' && $call->userId === (string) $this->bob->getKey());
        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->meta['email'] === 'nobody@example.test' && $call->userId === null);
    }

    private function assertInviteAnnounced(string $email, bool $sent, ?string $userId): void
    {
        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->action === 'invite'
            && $call->meta === ['email' => $email, 'sent' => $sent]
            && $call->userId === $userId);
    }

    /** @return array{list<string>, list<string>} the queries an invite to the address makes before the answer, and after it */
    private function queriesAroundTheAnswer(string $email): array
    {
        $token = $this->clientToken($this->shop);
        $queries = [];
        // Every query counts as before the answer until it comes.
        $beforeTheAnswer = PHP_INT_MAX;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        Event::listen(RequestHandled::class, function () use (&$queries, &$beforeTheAnswer) {
            $beforeTheAnswer = count($queries);
        });

        $this->withToken($token)->postJson(route('lanyard.directory.invites'), ['email' => $email, 'invite_url' => 'https://shop.example/invites/1'])->assertStatus(202);

        return [array_slice($queries, 0, $beforeTheAnswer), array_slice($queries, $beforeTheAnswer)];
    }

    /**
     * @param  list<string>  $queries
     * @return list<string> those that read a membership or an assignment
     */
    private static function readingAccess(array $queries): array
    {
        return array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'group_members') || str_contains($sql, 'client_assignments')));
    }
}

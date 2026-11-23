<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Launcher;
use Lanyard\Access\LauncherApp;
use Lanyard\Access\Members;
use Lanyard\Access\RequestableApp;
use Lanyard\Access\RequestState;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;

/**
 * The launcher's API (Lanyard\Access\Launcher, handoff 3, assumed choice
 * 16): the apps a person may use now that have an initiate login URI, each
 * linking there with this provider as iss (OIDC Core 4), and the apps they
 * may ask to use, with their latest request's state.
 */
final class LauncherTest extends TestCase
{
    private const string ISSUER = 'https://idp.example';

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lanyard.issuer' => self::ISSUER]);
        $this->ada = User::fixture('Ada');
    }

    public function test_the_apps_a_person_may_use_link_to_their_initiate_login_uri_with_this_provider_as_iss_by_name(): void
    {
        $this->register('wiki', ClientAccess::Everyone, 'https://wiki.example/auth/initiate-login');
        $this->register('crm', ClientAccess::Everyone, 'https://crm.example/sso?tenant=7&from=idp');
        $this->register('mail', ClientAccess::Everyone, null);
        $this->assignAda($this->register('books', ClientAccess::Assigned, 'https://books.example/login'));
        $this->register('payroll', ClientAccess::Assigned, 'https://payroll.example/login');

        $this->assertEquals([
            new LauncherApp($this->id('books'), 'books', 'https://books.example/login?iss=https%3A%2F%2Fidp.example'),
            new LauncherApp($this->id('crm'), 'crm', 'https://crm.example/sso?tenant=7&from=idp&iss=https%3A%2F%2Fidp.example'),
            new LauncherApp($this->id('wiki'), 'wiki', 'https://wiki.example/auth/initiate-login?iss=https%3A%2F%2Fidp.example'),
        ], $this->apps());
    }

    public function test_an_app_the_person_lost_doesnt_show(): void
    {
        $books = $this->register('books', ClientAccess::Assigned, 'https://books.example/login');
        $wiki = $this->register('wiki', ClientAccess::Assigned, 'https://wiki.example/login');
        $crm = $this->register('crm', ClientAccess::Everyone, 'https://crm.example/login');
        $this->assignAda($books);
        app(Groups::class)->create('staff', null, null);
        app(Members::class)->add('staff', $this->ada->email, null, null);
        app(Assignments::class)->assignGroup($wiki, 'staff', null, null);
        $this->assertSame(['books', 'crm', 'wiki'], $this->appNames());

        app(Assignments::class)->unassignPerson($books, $this->ada->email, null);
        app(Members::class)->remove('staff', $this->ada->email, null);
        app(Assignments::class)->setAccess($crm, ClientAccess::Assigned, null);

        $this->assertSame([], $this->appNames());
    }

    public function test_an_expired_assignment_or_membership_doesnt_show_from_the_moment_it_expires(): void
    {
        $this->freezeSecond();
        $this->assignAda($this->register('books', ClientAccess::Assigned, 'https://books.example/login'), '+1 hour');
        app(Groups::class)->create('staff', null, null);
        app(Members::class)->add('staff', $this->ada->email, '+2 hours', null);
        app(Assignments::class)->assignGroup($this->register('wiki', ClientAccess::Assigned, 'https://wiki.example/login'), 'staff', null, null);

        $this->travel(3599)->seconds();
        $this->assertSame(['books', 'wiki'], $this->appNames());

        $this->travel(1)->seconds();
        $this->assertSame(['wiki'], $this->appNames(), 'unswept');

        $this->travel(1)->hour();
        app(ExpiredAccess::class)->end();
        $this->assertSame([], $this->appNames());
    }

    public function test_a_revoked_app_or_one_whose_initiate_login_uri_its_redirect_uris_left_behind_doesnt_show(): void
    {
        $this->register('books', ClientAccess::Everyone, 'https://books.example/login');
        $this->register('wiki', ClientAccess::Everyone, 'https://wiki.example/login');
        $this->assertSame(['books', 'wiki'], $this->appNames());

        Client::query()->whereKey($this->id('books'))->update(['revoked' => true]);
        app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'wiki', redirectUris: ['https://wiki.example.org/callback'], id: $this->id('wiki')));

        $this->assertSame('https://wiki.example/login', $this->client('wiki')->initiate_login_uri);
        $this->assertSame([], $this->appNames());
    }

    public function test_the_apps_a_person_may_ask_for_show_with_their_latest_requests_state_and_no_others(): void
    {
        $approver = (string) User::fixture('Op')->getKey();
        $payroll = $this->requestable('payroll');
        $books = $this->requestable('books', 'https://books.example/login');
        $this->register('hr', ClientAccess::Assigned, 'https://hr.example/login');
        $this->register('wiki', ClientAccess::Everyone, 'https://wiki.example/login');
        $this->assignAda($this->requestable('crm'));
        $this->requestable('old');
        Client::query()->whereKey($this->id('old'))->update(['revoked' => true]);
        app(AccessRequests::class)->request((string) User::fixture('Bo')->getKey(), $payroll->id, null);

        $this->assertEquals([new RequestableApp($books->id, 'books', null), new RequestableApp($payroll->id, 'payroll', null)], $this->requestableApps());

        $asked = app(AccessRequests::class)->request($this->adaId(), $payroll->id, null);
        $this->assertEquals([null, RequestState::Pending], $this->requestStates());

        app(AccessRequests::class)->deny($asked->id, $approver, null);
        $this->assertEquals([null, RequestState::Denied], $this->requestStates());

        $askedAgain = app(AccessRequests::class)->request($this->adaId(), $payroll->id, null);
        $this->assertEquals([null, RequestState::Pending], $this->requestStates());

        app(AccessRequests::class)->approve($askedAgain->id, $approver, null);
        $this->assertEquals([new RequestableApp($books->id, 'books', null)], $this->requestableApps());
        $this->assertSame(['wiki'], $this->appNames(), 'payroll has no initiate login URI');
    }

    private function register(string $name, ClientAccess $access, ?string $initiateLoginUri): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            access: $access,
            initiateLoginUri: $initiateLoginUri,
        ));
    }

    private function requestable(string $name, ?string $initiateLoginUri = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            access: ClientAccess::Assigned,
            requestable: true,
            initiateLoginUri: $initiateLoginUri,
        ));
    }

    private function assignAda(Client $client, ?string $expires = null): void
    {
        app(Assignments::class)->assignPerson($client, $this->ada->email, $expires, null);
    }

    /** @return list<LauncherApp> */
    private function apps(): array
    {
        return app(Launcher::class)->appsFor($this->adaId());
    }

    /** @return list<string> */
    private function appNames(): array
    {
        return array_map(fn (LauncherApp $app) => $app->name, $this->apps());
    }

    /** @return list<RequestableApp> */
    private function requestableApps(): array
    {
        return app(Launcher::class)->requestableBy($this->adaId());
    }

    /** @return list<RequestState|null> Ada's for books and payroll, in that order */
    private function requestStates(): array
    {
        return array_map(fn (RequestableApp $app) => $app->requestState, $this->requestableApps());
    }

    private function client(string $name): Client
    {
        return Client::query()->where('name', $name)->sole();
    }

    private function id(string $name): string
    {
        return $this->client($name)->id;
    }

    private function adaId(): string
    {
        return (string) $this->ada->getKey();
    }
}

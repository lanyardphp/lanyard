<?php

namespace Lanyard\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lanyard\Models\Client;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Tests\Fixtures\User;
use stdClass;

/**
 * Back-channel logout through a real queue (the database driver, worked
 * one job at a time, as a worker takes them), for the tests of delivery
 * itself.
 */
trait DeliversLogoutTokens
{
    use SignsIn;

    protected function setUpDeliversLogoutTokens(): void
    {
        // Failed jobs where the test's database is, not Testbench's own file.
        config(['queue.default' => 'database', 'queue.failed.database' => config('database.default')]);
    }

    /** Every client's back-channel endpoint answers this from now on (a response, or a sequence). */
    protected function clientsAnswer(mixed $answer): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*.example/backchannel' => $answer]);
    }

    /** One job off the queue, as a worker takes it. */
    protected function work(string $queue = 'default'): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0]);
    }

    protected function sweep(): void
    {
        $this->assertSame(0, Artisan::call('lanyard:sweep'));
    }

    /** Signed in to the client in this many more IdP sessions of one person, then signed out of all of them at once. */
    protected function endSessionsWith(Client $client, int $sessions): void
    {
        $user = User::fixture();

        for ($signedIn = 0; $signedIn < $sessions; $signedIn++) {
            $this->host()->signIn($user);
            $this->signInTo($client);
        }

        app(IdpSessions::class)->everyoneSignedOut(now()->getTimestamp());
    }

    /** @return list<stdClass> the deliveries owed to this client, in the order they were owed */
    protected function deliveriesTo(Client $client): array
    {
        return array_values(DB::table('lanyard_event_deliveries')->where('client_id', $client->id)->orderBy('id')->get()->all());
    }

    /** How many logout tokens this client was sent. */
    protected function sentTo(Client $client): int
    {
        return collect(Http::recorded())->filter(fn (array $exchange) => $exchange[0]->url() === $client->backchannel_logout_uri)->count();
    }
}

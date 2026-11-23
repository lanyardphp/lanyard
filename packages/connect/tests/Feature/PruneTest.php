<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Lanyard\Connect\ConnectMisconfigured;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

class PruneTest extends TestCase
{
    #[Test]
    public function it_forgets_the_rows_of_local_sessions_that_ended_on_their_own(): void
    {
        config(['lanyard-connect.session_store' => 'database', 'session.lifetime' => 120]);
        DB::table('sessions')->insert(['id' => 'live', 'payload' => base64_encode('a:0:{}'), 'last_activity' => time()]);
        DB::table('sso_sessions')->insert([
            ['sid' => 'a', 'session_id' => 'live', 'created_at' => now()->subHours(3)],
            ['sid' => 'b', 'session_id' => 'expired', 'created_at' => now()->subHours(3)],
            ['sid' => 'c', 'session_id' => 'not-written-yet', 'created_at' => now()],
        ]);

        $this->assertSame(0, Artisan::call('lanyard-connect:prune'));

        $this->assertStringContainsString('Forgot 1 ended sessions.', Artisan::output());

        $this->assertSame(['live', 'not-written-yet'], DB::table('sso_sessions')->orderBy('id')->pluck('session_id')->all());
    }

    #[Test]
    public function it_cannot_tell_on_the_cookie_driver(): void
    {
        config(['lanyard-connect.session_store' => 'cookie']);

        $this->expectException(ConnectMisconfigured::class);
        $this->expectExceptionMessage("The cookie session driver keeps sessions in the browser, so lanyard-connect:prune can't tell which have ended.");

        Artisan::call('lanyard-connect:prune');
    }

    #[Test]
    public function it_runs_daily_on_one_server(): void
    {
        $prunes = $this->scheduledPrunes();

        $this->assertCount(1, $prunes);
        $this->assertSame(['0 0 * * *', true], [$prunes[0]->expression, $prunes[0]->onOneServer]);
    }

    #[Test]
    #[DefineEnvironment('scheduledByTheHost')]
    public function a_host_can_schedule_it_itself(): void
    {
        $this->assertSame([], $this->scheduledPrunes());
    }

    #[Test]
    #[DefineEnvironment('onTheCookieDriver')]
    public function it_is_left_out_of_the_schedule_on_the_cookie_driver(): void
    {
        $this->assertSame([], $this->scheduledPrunes());
    }

    protected function scheduledByTheHost(Application $app): void
    {
        $app['config']->set('lanyard-connect.schedule', false);
    }

    protected function onTheCookieDriver(Application $app): void
    {
        $app['config']->set('lanyard-connect.session_store', 'cookie');
    }

    /** @return list<Event> */
    private function scheduledPrunes(): array
    {
        return array_values(array_filter(
            app(Schedule::class)->events(),
            fn (Event $event) => str_ends_with((string) $event->command, 'lanyard-connect:prune'),
        ));
    }
}

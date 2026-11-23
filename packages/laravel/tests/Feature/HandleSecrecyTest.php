<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use RuntimeException;
use SensitiveParameterValue;

/**
 * A handle signs nobody in, but it's what the browser's Laravel session
 * holds and Lanyard finds the IdP session by, so it stays there: the tables
 * hold its SHA-256 (and the core a copy encrypted under LANYARD_SECRETS),
 * and no event, log entry or queued job carries it.
 */
final class HandleSecrecyTest extends TestCase
{
    use SignsIn;

    public function test_no_table_event_log_entry_or_queued_job_holds_a_handle(): void
    {
        $dispatched = [];
        Event::listen('*', function (string $event, array $payload) use (&$dispatched) {
            $dispatched[] = $event.' '.json_encode($payload, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        Queue::fake();
        $user = User::fixture();
        $app = $this->registerApp('app');

        $this->signIn($user);
        $this->signInTo($app);
        $handles = [$this->handle()];
        $this->inBrowser('second')->signIn($user);
        $this->signInTo($app);
        $handles[] = $this->handle();
        $this->post('/logout-other-devices', ['password' => 'password']);
        $this->inBrowser('first')->get('/dashboard')->assertRedirect('/login');
        $this->inBrowser('second')->post('/logout');
        $user->delete();

        $stored = collect(Schema::getTableListing(schemaQualified: false))->map(fn (string $table) => json_encode($this->app['db']->table($table)->get()))->implode("\n");
        $queued = collect(Queue::pushedJobs())->flatten(1)->map(fn (array $pushed) => serialize($pushed['job']))->implode("\n");
        $this->assertNotEmpty($dispatched);
        $this->assertNotSame('', $queued, 'The logout tokens are queued.');

        foreach ($handles as $handle) {
            $this->assertStringNotContainsString($handle, $stored);
            $this->assertStringNotContainsString($handle, implode("\n", $dispatched));
            $this->assertStringNotContainsString($handle, $queued);
        }
    }

    /** An error tracker that keeps each frame's arguments (exception_ignore_args off) would send them off the host. */
    public function test_no_stack_frame_of_a_failure_ending_the_session_holds_its_handle(): void
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $this->signIn(User::fixture());
        $this->signInTo($this->registerApp('app'));
        $handle = $this->handle();
        $this->app['db']->connection()->beforeExecuting(function (string $query) {
            if (str_contains($query, 'lanyard_security_events')) {
                throw new RuntimeException('Failing on purpose, as a deadlock would.');
            }
        });

        try {
            $this->withoutExceptionHandling()->post('/logout');
            $this->fail('Ending the IdP session should have failed on its security event.');
        } catch (RuntimeException $failure) {
            $trace = $failure->getTrace();
            $arguments = [];
            array_walk_recursive($trace, function (mixed $argument) use (&$arguments) {
                $arguments[] = is_string($argument) ? $argument : get_debug_type($argument);
            });

            $this->assertContains(SensitiveParameterValue::class, $arguments, 'The frames hold their arguments.');
            $this->assertNotContains($handle, $arguments);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }
}

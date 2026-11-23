<?php

namespace Lanyard\Laravel\Tests\Feature;

use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/** Deleting someone ends every session of theirs at once, not at the next sweep. */
final class DeletedUserTest extends TestCase
{
    use SignsIn;

    public function test_deleting_someone_ends_all_their_sessions_at_once_and_nobody_elses(): void
    {
        $app = $this->registerApp('app');
        $deleted = User::fixture('Ada');

        $this->signIn($deleted);
        $first = $this->signInTo($app);
        $this->inBrowser('second')->signIn($deleted);
        $second = $this->signInTo($app);
        $this->inBrowser('someone else')->signIn(User::fixture('Grace'));
        $someoneElse = $this->signInTo($app);

        $deleted->delete();

        $this->assertEnded([$first, $second]);
        $this->assertLive([$someoneElse]);
    }
}

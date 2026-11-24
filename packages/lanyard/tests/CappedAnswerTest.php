<?php

namespace Lanyard\Tests;

use GuzzleHttp\Psr7\Response;
use Lanyard\Security\CappedAnswer;
use PHPUnit\Framework\TestCase;

final class CappedAnswerTest extends TestCase
{
    public function test_an_answer_over_the_limit_comes_back_as_its_status_and_headers_alone(): void
    {
        $cap = new CappedAnswer(10);
        $options = $cap->options();
        $options['on_headers'](new Response(400, ['Retry-After' => '5'], 'partly read'));
        $this->assertTrue($options['progress'](0, 11));
        $answer = $cap->stoppedWithoutBody();

        $this->assertNotNull($answer);
        $this->assertSame(400, $answer->status());
        $this->assertSame('5', $answer->header('Retry-After'));
        $this->assertSame('', $answer->body());
    }

    public function test_an_answer_within_the_limit_is_read_as_usual(): void
    {
        $cap = new CappedAnswer(10);
        $options = $cap->options();
        $options['on_headers'](new Response(400));

        $this->assertFalse($options['progress'](10, 10));
        $this->assertNull($cap->stoppedWithoutBody());
    }

    public function test_an_answer_stopped_before_its_headers_came_has_none(): void
    {
        $cap = new CappedAnswer(10);
        $cap->options()['progress'](11, 0);

        $this->assertTrue($cap->isOver());
        $this->assertNull($cap->stoppedWithoutBody());
    }
}

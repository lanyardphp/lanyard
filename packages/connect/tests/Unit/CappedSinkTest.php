<?php

namespace Lanyard\Connect\Tests\Unit;

use GuzzleHttp\Psr7\Utils;
use Lanyard\Connect\CappedSink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The sink that holds connect's caps on Guzzle 7, which ignores the progress
 * callback's answer: written to straight, so CI on Guzzle 8 checks it too.
 */
class CappedSinkTest extends TestCase
{
    #[Test]
    public function it_takes_up_to_the_limit_and_nothing_past_it(): void
    {
        $over = 0;
        $sink = new CappedSink(Utils::streamFor(''), 10, function () use (&$over): void {
            $over++;
        });

        $this->assertSame(6, $sink->write('abcdef'));
        $this->assertSame(4, $sink->write('ghij'), 'Up to the limit is taken.');
        $this->assertSame(0, $over);

        $this->assertSame(0, $sink->write('k'), 'A short write, which stops curl.');
        $this->assertSame(1, $over);
        $this->assertSame('abcdefghij', (string) $sink);
    }

    #[Test]
    public function a_write_that_would_cross_the_limit_takes_nothing_of_it(): void
    {
        $over = false;
        $sink = new CappedSink(Utils::streamFor(''), 10, function () use (&$over): void {
            $over = true;
        });
        $sink->write('abcdef');

        $this->assertSame(0, $sink->write('ghijk'));
        $this->assertTrue($over);
        $this->assertSame('abcdef', (string) $sink);
    }
}

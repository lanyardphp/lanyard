<?php

namespace Lanyard\Tests;

use Closure;
use Illuminate\Contracts\Validation\Factory;
use Lanyard\Security\HostResolver;
use Lanyard\Security\PublicUrl;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A host is checked as curl reaches it: IDNA maps it to ASCII first, so
 * digits written another way are still the address they spell.
 */
final class PublicUrlTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function loopbackHosts(): array
    {
        return [
            'hex and a last part of three bytes' => ['http://0x7f.1/'],
            'full-width digits' => ['http://１２７.1/'],
            'a full-width hex part' => ['http://０x7f.1/'],
            'a circled digit' => ['http://①27.1/'],
        ];
    }

    #[DataProvider('loopbackHosts')]
    public function test_a_host_spelling_a_loopback_address_is_refused(string $url): void
    {
        $this->assertTrue($this->refuses($url, new HostResolver));
    }

    public function test_a_host_idna_cannot_map_is_refused(): void
    {
        $this->assertTrue($this->refuses('https://xn--zz/backchannel', $this->resolving(fn () => [])));
        $this->assertTrue($this->refuses('https://'.str_repeat('a', 64).'.example/backchannel', $this->resolving(fn () => [])));
    }

    public function test_a_name_is_resolved_as_ascii(): void
    {
        $asked = [];

        $this->assertFalse($this->refuses('https://bücher.example/backchannel', $this->resolving(function (string $host) use (&$asked) {
            $asked[] = $host;

            return ['8.8.8.8'];
        })));
        $this->assertSame(['xn--bcher-kva.example'], $asked);
    }

    public function test_a_public_address_passes(): void
    {
        $this->assertFalse($this->refuses('https://8.8.8.8/backchannel', new HostResolver));
        $this->assertFalse($this->refuses('https://[2001:4860:4860::8888]/backchannel', new HostResolver));
    }

    private function refuses(string $url, HostResolver $resolver): bool
    {
        return $this->app->make(Factory::class)->make(['url' => $url], ['url' => [new PublicUrl(true, $resolver)]])->fails();
    }

    /** @param  Closure(string): list<string>  $answer  the addresses a host resolves to */
    private function resolving(Closure $answer): HostResolver
    {
        return new class($answer) extends HostResolver
        {
            /** @param  Closure(string): list<string>  $answer */
            public function __construct(private readonly Closure $answer) {}

            public function addresses(string $host): array
            {
                return ($this->answer)($host);
            }
        };
    }
}

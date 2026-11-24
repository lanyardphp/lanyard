<?php

namespace Lanyard\Tests;

use Lanyard\Security\HostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Numeric hosts read as getaddrinfo reads them (inet_aton's forms), which is
 * what curl connects to. Each expectation is what getaddrinfo with
 * AI_NUMERICHOST gives with glibc 2.43; null where it refuses the host.
 */
final class HostResolverTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function hosts(): array
    {
        return [
            'dotted decimal' => ['192.0.2.1', '192.0.2.1'],
            'hex and a last part of three bytes' => ['0x7f.1', '127.0.0.1'],
            'capital X' => ['0X7F.1', '127.0.0.1'],
            'octal' => ['0177.0.0.1', '127.0.0.1'],
            'octal with leading zeros' => ['01.02.03.04', '1.2.3.4'],
            'one decimal part' => ['2130706433', '127.0.0.1'],
            'one hex part' => ['0x7f000001', '127.0.0.1'],
            'two parts' => ['127.1', '127.0.0.1'],
            'a last part of two bytes' => ['1.2.0xffff', '1.2.255.255'],
            'the largest one-part address' => ['4294967295', '255.255.255.255'],
            'the largest in octal' => ['037777777777', '255.255.255.255'],
            'zero' => ['0', '0.0.0.0'],
            'many leading zeros' => ['0x000000000007f.1', '127.0.0.1'],
            'a byte over 255' => ['256.0.0.1', null],
            'a last part too big for one byte' => ['0x1.0x1.0x1.0x100', null],
            'a last part too big for two bytes' => ['1.2.0x10000', null],
            'a byte over 255 before the last part' => ['256.1', null],
            'over 32 bits' => ['4294967296', null],
            'over 32 bits in hex' => ['0x100000000', null],
            'five parts' => ['1.2.3.4.5', null],
            'an 8 in octal' => ['08.0.0.1', null],
            'hex without digits' => ['0x', null],
            'an empty part' => ['1..1', null],
            'a trailing dot' => ['1.2.3.4.', null],
            'a leading dot' => ['.1', null],
            'a sign' => ['-1', null],
            'an exponent' => ['1e3', null],
            'whitespace' => [' 1', null],
            'a trailing newline' => ["1\n", null],
            'a name' => ['localhost', null],
            'an IPv6 address' => ['::1', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('hosts')]
    public function test_numeric_hosts_are_read_as_inet_aton_reads_them(string $host, ?string $address): void
    {
        $this->assertSame($address, HostResolver::numericIpv4($host));
    }

    public function test_a_numeric_host_is_its_address_alone(): void
    {
        $this->assertSame(['127.0.0.1'], new HostResolver()->addresses('0x7f.1'));
    }
}

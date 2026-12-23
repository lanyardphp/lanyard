<?php

namespace Lanyard\Security;

/**
 * What a host name resolves to: its IPv4 addresses as the system resolver
 * gives them (the hosts file included) and its IPv6 addresses from DNS.
 * A numeric host (2130706433, 0x7f.1, 0177.0.0.1, 127.1) is the one IPv4
 * address getaddrinfo, and so curl, reads it as (numericIpv4()), whatever
 * gethostbynamel() makes of it: recent glibc no longer resolves some of
 * those forms there. Swapped for fixed answers in tests.
 *
 * @internal
 */
class HostResolver
{
    /** @return list<string> */
    public function addresses(string $host): array
    {
        $numeric = self::numericIpv4($host);
        if ($numeric !== null) {
            return [$numeric];
        }

        $ipv4 = gethostbynamel($host) ?: [];
        $ipv6 = @dns_get_record($host, DNS_AAAA) ?: [];

        return [...$ipv4, ...array_column($ipv6, 'ipv6')];
    }

    /**
     * The IPv4 address a numeric host stands for, read as inet_aton() reads
     * it, or null when it isn't one. One to four dot-separated parts, each
     * decimal, octal (a leading 0) or hexadecimal (0x); every part but the
     * last is a byte, and the last fills the bytes that remain, so 127.1 is
     * 127.0.0.1 and 2130706433 is too. Nothing else is accepted: no signs,
     * empty parts or whitespace, and an 8 or 9 makes an octal part invalid.
     */
    public static function numericIpv4(string $host): ?string
    {
        $parts = explode('.', $host);
        if (count($parts) > 4) {
            return null;
        }

        $values = [];
        foreach ($parts as $part) {
            $value = self::numericPart($part);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        $last = array_pop($values);
        if (array_any($values, fn (int $value) => $value > 0xFF) || $last >= 2 ** (8 * (4 - count($values)))) {
            return null;
        }

        $address = $last;
        foreach ($values as $index => $value) {
            $address |= $value << (8 * (3 - $index));
        }

        return long2ip($address);
    }

    /** One part's value, or null when it isn't a number or exceeds 32 bits. */
    private static function numericPart(string $part): ?int
    {
        [$digits, $base] = match (true) {
            preg_match('/^0x([0-9a-f]+)$/Di', $part, $hex) === 1 => [$hex[1], 16],
            preg_match('/^0[0-7]*$/D', $part) === 1 => [$part, 8],
            preg_match('/^[1-9][0-9]*$/D', $part) === 1 => [$part, 10],
            default => [null, 0],
        };
        if ($digits === null) {
            return null;
        }

        $value = 0;
        foreach (str_split($digits) as $digit) {
            $value = $value * $base + (int) hexdec($digit);
            if ($value > 0xFFFFFFFF) {
                return null;
            }
        }

        return $value;
    }
}

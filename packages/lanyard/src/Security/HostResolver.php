<?php

namespace Lanyard\Security;

/**
 * What a host name resolves to: its IPv4 addresses as the system resolver
 * gives them (the hosts file, and numeric forms like 2130706433, included)
 * and its IPv6 addresses from DNS. Swapped for fixed answers in tests.
 */
class HostResolver
{
    /** @return list<string> */
    public function addresses(string $host): array
    {
        $ipv4 = gethostbynamel($host) ?: [];
        $ipv6 = @dns_get_record($host, DNS_AAAA) ?: [];

        return [...$ipv4, ...array_column($ipv6, 'ipv6')];
    }
}

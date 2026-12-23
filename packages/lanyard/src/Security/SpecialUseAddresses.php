<?php

namespace Lanyard\Security;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Addresses the IdP's own requests (back-channel logout) never go to outside
 * local and testing: loopback, private networks, link-local (cloud metadata
 * at 169.254.169.254), shared CGNAT space, unique-local, and every other
 * range IANA lists as special-purpose, so that whoever registers a client
 * can't aim the IdP's POSTs at its own network (SSRF).
 *
 * @internal
 */
final class SpecialUseAddresses
{
    /**
     * IANA's IPv4 and IPv6 special-purpose address registries
     * (https://www.iana.org/assignments/iana-ipv4-special-registry,
     * https://www.iana.org/assignments/iana-ipv6-special-registry) and IPv4
     * multicast. In IPv6, everything outside global unicast (2000::/3) too,
     * which takes in loopback, IPv4-mapped (::ffff:0:0/96) and NAT64
     * (64:ff9b::/96) addresses, unique-local, link-local and multicast.
     */
    private const array RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '192.175.48.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/3', '4000::/2', '8000::/1',
        '2001::/23', '2001:db8::/32', '2002::/16', '2620:4f:8000::/48', '3fff::/20',
    ];

    /** Anything that isn't an IP address counts as special-use too. */
    public static function contains(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP) === false || IpUtils::checkIp($address, self::RANGES);
    }
}

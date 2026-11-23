<?php

namespace Lanyard\Assurance;

/** How a session was verified, as the ID token tells it. */
final readonly class AuthenticationContext
{
    /**
     * @param  string  $acr  one of the host's levels (Assurance::levels())
     * @param  list<string>  $amr  RFC 8176 values
     * @param  int  $authTime  the oldest verification among the methods $amr lists, as a Unix time
     */
    public function __construct(public string $acr, public array $amr, public int $authTime) {}
}

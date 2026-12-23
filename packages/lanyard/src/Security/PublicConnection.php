<?php

namespace Lanyard\Security;

use CurlHandle;
use RuntimeException;

/**
 * One request of the IdP's own, stopped outside local and testing
 * (HttpsRequirement) once curl has connected and before anything is sent,
 * when the address it connected to is special-use (SpecialUseAddresses).
 * Checking the address actually connected to, not a name looked up
 * beforehand, leaves DNS no moment to answer differently in between.
 *
 * @internal
 */
final class PublicConnection
{
    private string $refusedAddress = '';

    /** @param  bool  $required  whether the address has to be public here (HttpsRequirement) */
    public function __construct(private readonly bool $required) {}

    /** @return array<string, mixed> Guzzle request options */
    public function options(): array
    {
        if (! $this->required) {
            return [];
        }

        return ['curl' => [CURLOPT_PREREQFUNCTION => $this->check(...)]];
    }

    public function wasRefused(): bool
    {
        return $this->refusedAddress !== '';
    }

    public function refusal(): RuntimeException
    {
        return new RuntimeException("Nothing was sent: the connection reached {$this->refusedAddress}, a special-use address (loopback, private, link-local and the like).");
    }

    private function check(CurlHandle $handle, string $connectedTo): int
    {
        if (! SpecialUseAddresses::contains($connectedTo)) {
            return CURL_PREREQFUNC_OK;
        }

        $this->refusedAddress = $connectedTo;

        return CURL_PREREQFUNC_ABORT;
    }
}

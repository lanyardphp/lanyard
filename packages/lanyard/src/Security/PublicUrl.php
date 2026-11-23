<?php

namespace Lanyard\Security;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Outside local and testing (HttpsRequirement), a URL the IdP itself sends
 * requests to has to reach the public internet: its host can't be, or
 * resolve to, a special-use address (SpecialUseAddresses). A host that
 * doesn't resolve yet has nothing to reach; every delivery checks the
 * address it connects to again (PublicConnection), since DNS answers change.
 * The message names no address: a client making a stream sees it, and
 * mustn't learn what names resolve to inside the IdP's network.
 */
final readonly class PublicUrl implements ValidationRule
{
    /** @param  bool  $required  whether the address has to be public here (HttpsRequirement) */
    public function __construct(private bool $required, private HostResolver $resolver) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->required || ! is_string($value)) {
            return;
        }

        $host = trim((string) parse_url($value, PHP_URL_HOST), '[]');
        $addresses = filter_var($host, FILTER_VALIDATE_IP) === false ? $this->resolver->addresses($host) : [$host];
        if (array_any($addresses, SpecialUseAddresses::contains(...))) {
            $fail('The :attribute field must reach a public address, not a special-use one (loopback, private, link-local and the like).');
        }
    }
}

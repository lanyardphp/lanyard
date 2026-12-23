<?php

namespace Lanyard\Security;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Outside local and testing (HttpsRequirement), a URL the IdP itself sends
 * requests to has to reach the public internet: its host can't be, or
 * resolve to, a special-use address (SpecialUseAddresses). A name is
 * resolved as curl resolves it, once IDNA (UTS #46) has mapped it to ASCII,
 * so full-width or circled digits are the digits they stand for, and one
 * that doesn't map is refused. A host that doesn't resolve yet has nothing
 * to reach; every delivery checks the address it connects to again
 * (PublicConnection), since DNS answers change.
 * The message names no address: a client making a stream sees it, and
 * mustn't learn what names resolve to inside the IdP's network.
 *
 * @internal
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
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            // As curl maps it before resolving: １２７.1 is 127.1, which is 127.0.0.1.
            $host = $host === '' ? false : idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            // One that doesn't map, or no host at all, counts as special-use, as anything that isn't an address does.
            $addresses = $host === false ? [''] : $this->resolver->addresses($host);
        } else {
            $addresses = [$host];
        }
        if (array_any($addresses, SpecialUseAddresses::contains(...))) {
            $fail('The :attribute field must reach a public address, not a special-use one (loopback, private, link-local and the like).');
        }
    }
}

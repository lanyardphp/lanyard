<?php

// Who may make an account (App\Registration\WhoMayRegister). "invite", the
// default: only someone holding an invitation (lanyard/directory's), under
// the address it was sent to, plus any address at one of the allowed
// domains (exact domains, comma-separated, subdomains not included).
// "open": anyone. Any other mode counts as "invite".
return [
    'mode' => env('OIDC_REGISTRATION', 'invite'),

    'allowed_domains' => array_values(array_filter(array_map(
        fn (string $domain) => strtolower(trim($domain)),
        explode(',', (string) env('OIDC_REGISTRATION_DOMAINS')),
    ))),
];

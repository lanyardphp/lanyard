<?php

namespace App\Registration;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Lanyard\Directory\Contracts\Invitations;

/**
 * Who may make an account (config/registration.php). By default only
 * someone holding an invitation (lanyard/directory's), under the address it
 * was sent to, plus any address at an allowed domain; "open" lets anyone.
 */
final readonly class WhoMayRegister
{
    public function __construct(private Invitations $invitations) {}

    public function allows(Request $request, string $email): bool
    {
        return $this->isOpen()
            || in_array(Str::lower(Str::afterLast($email, '@')), $this->allowedDomains(), true)
            || $this->invitations->holdsInvitationFor($request, $email);
    }

    /**
     * What the registration page needs to say: whether anyone may register,
     * whether this browser holds an invitation, and which domains need none.
     *
     * @return array{open: bool, invited: bool, domains: list<string>}
     */
    public function forPage(Request $request): array
    {
        return [
            'open' => $this->isOpen(),
            'invited' => $this->invitations->holdsInvitation($request),
            'domains' => $this->allowedDomains(),
        ];
    }

    private function isOpen(): bool
    {
        return config('registration.mode') === 'open';
    }

    /** @return list<string> */
    private function allowedDomains(): array
    {
        return config('registration.allowed_domains');
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Keyring;

use App\Models\User;
use App\Registration\WhoMayRegister;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Keyring\Contracts\CreatesNewUsers;
use Keyring\Facades\Keyring;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * Validate a registration. Don't check here whether the address is
     * taken: Keyring does, once this has passed, and by default answers the
     * same way either way, so nobody can use the form to find out who has
     * an account. Whether the address may register at all is checked here
     * (WhoMayRegister), for every address alike.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        $input['email'] = is_string($input['email'] ?? null) ? Keyring::normalizeUsername($input['email']) : null;

        return Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', $this->invited(...)],
            'password' => $this->passwordRules(context: [$input['name'] ?? null, $input['email']]),
        ])->validate();
    }

    /** By invitation, under the address it was sent to, unless config/registration.php opens registration wider. */
    private function invited(string $attribute, mixed $email, Closure $fail): void
    {
        if (! is_string($email) || ! app(WhoMayRegister::class)->allows(request(), $email)) {
            $fail('Registering here takes an invitation, under the address it was sent to.');
        }
    }

    /**
     * Create the user from what validate() returned. Keyring only calls
     * this for an address nobody has.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): User
    {
        return User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => Hash::make(Arr::string($input, 'password')),
        ]);
    }
}

<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Lanyard\Connect\SsoDomains;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    public function __construct(private readonly SsoDomains $ssoDomains) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): User
    {
        // An address at a domain that signs in with SSO (lanyard-connect.domains) gets no password here.
        $this->ssoDomains->assertMayUsePassword(is_string($input['email'] ?? null) ? $input['email'] : '');

        /** @var array{name: string, email: string, password: string} $valid */
        $valid = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ])->validate();

        return User::create([
            'name' => $valid['name'],
            'email' => $valid['email'],
            'password' => Hash::make($valid['password']),
        ]);
    }
}

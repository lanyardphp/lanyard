<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;

/** A host's user that is neither a model nor a GenericUser, from a provider of its own (LookupProvider). */
final class PlainUser implements Authenticatable
{
    public function __construct(public readonly string $id, public readonly string $table) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}

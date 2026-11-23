<?php

namespace Lanyard\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/** The host's people, found without knowing its user model or users table. */
interface People
{
    public function find(string $id): ?Authenticatable;

    /**
     * @param  list<string>  $ids
     * @return array<string, Authenticatable> by identifier, the gone left out
     */
    public function findMany(array $ids): array;

    /** The person who signs in with this login identifier (a login_hint), or null. */
    public function findByLogin(string $login): ?Authenticatable;
}

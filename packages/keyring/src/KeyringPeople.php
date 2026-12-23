<?php

namespace Lanyard\Keyring;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Keyring\KeyringManager;
use Lanyard\People\UserProviderPeople;

/**
 * The guard's people, found by a login as Keyring finds them at sign in:
 * its username attribute, normalised its way; and let sign in as Keyring
 * lets them (Keyring::allowSignInWhen()).
 *
 * @internal
 */
final class KeyringPeople extends UserProviderPeople
{
    public function __construct(AuthManager $auth, Repository $config, private readonly KeyringManager $keyring)
    {
        parent::__construct($auth, $config);
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return $this->provider()->retrieveByCredentials([$this->keyring->username() => $this->keyring->normalizeUsername($login)]);
    }

    public function allowsSignIn(Authenticatable $person): bool
    {
        return $person instanceof Model && $this->keyring->allowsSignIn($person);
    }
}

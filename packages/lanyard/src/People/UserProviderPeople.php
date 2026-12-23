<?php

namespace Lanyard\People;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Config\Repository;
use Lanyard\Contracts\People;
use Lanyard\Contracts\SignInGate;
use LogicException;

/**
 * The host's people through its guard's user provider (lanyard.guard): no
 * user model or users table assumed. A login is the email address. Nothing
 * here says who may not sign in, so everyone may (SignInGate): an adapter
 * that knows says otherwise.
 *
 * @internal
 */
class UserProviderPeople implements People, SignInGate
{
    public function __construct(private readonly AuthManager $auth, private readonly Repository $config) {}

    public function find(string $id): ?Authenticatable
    {
        return $this->provider()->retrieveById($id);
    }

    public function findMany(array $ids): array
    {
        $provider = $this->provider();

        $people = $provider instanceof EloquentUserProvider
            ? $this->retrieveManyByIds($provider, $ids)
            : array_filter(array_map($provider->retrieveById(...), $ids));

        return collect($people)->keyBy(fn (Authenticatable $person) => (string) $person->getAuthIdentifier())->all();
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return $this->provider()->retrieveByCredentials(['email' => trim($login)]);
    }

    public function allowsSignIn(Authenticatable $person): bool
    {
        return true;
    }

    /**
     * Whether this user is a record of the guard's Eloquent provider
     * (isModelOf()). False for a provider that isn't Eloquent. It asks no
     * database, so it holds for a row just deleted.
     */
    public function isOwnModel(Authenticatable $user): bool
    {
        $provider = $this->provider();

        return $provider instanceof EloquentUserProvider && self::isModelOf($provider, $user);
    }

    /**
     * Whether this user is one of the provider's records, not another
     * table's with the same ID: an instance of its model (a subclass too), on
     * the same connection and table, identified by the same attribute. The
     * connection by name, as a model read from the database names the
     * default one and a new model none.
     */
    public static function isModelOf(EloquentUserProvider $provider, Authenticatable $user): bool
    {
        $model = $provider->createModel();

        return $user instanceof $model
            && $user->getConnection()->getName() === $model->getConnection()->getName()
            && $user->getTable() === $model->getTable()
            && $user->getAuthIdentifierName() === $model->getAuthIdentifierName();
    }

    /**
     * In one query, matched as retrieveById() matches one: by the auth
     * identifier, which needn't be the key, through the provider's own query.
     *
     * @param  list<string>  $ids
     * @return array<int, Authenticatable>
     */
    private function retrieveManyByIds(EloquentUserProvider $provider, array $ids): array
    {
        $model = $provider->createModel();

        return $model->newQuery()
            ->tap($provider->getQueryCallback() ?? fn () => null)
            ->whereIn($model->getAuthIdentifierName(), $ids)
            ->get()->all();
    }

    protected function provider(): UserProvider
    {
        $guard = (string) $this->config->get('lanyard.guard');
        $provider = $this->config->get("auth.guards.{$guard}.provider");

        return $this->auth->createUserProvider(is_string($provider) ? $provider : null)
            ?? throw new LogicException("Lanyard's guard \"{$guard}\" (lanyard.guard) has no user provider in config/auth.php.");
    }
}

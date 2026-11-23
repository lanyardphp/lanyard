<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The app's own user for each person: nothing but the provider's subject.
 * Kept per (issuer, sub) in sso_identities (lanyard-connect.tables), or,
 * for an app with one provider, in a column of the users table
 * (users.subject_column).
 */
final readonly class ShadowUsers
{
    public function __construct(
        private DatabaseManager $db,
        private Repository $config,
        private ClockInterface $clock,
        private Providers $providers,
    ) {}

    /** The person's user, created empty on their first sign in. */
    public function for(Provider $provider, string $sub): Authenticatable&Model
    {
        $model = $this->model();
        $column = $this->subjectColumn();

        if ($column !== null) {
            return $model::query()->firstOrCreate([$column => $sub]);
        }

        $known = $this->idOf($provider, $sub);
        $user = $known === null ? null : $model::query()->find($known);

        if ($user !== null) {
            return $user;
        }

        // The app deleted their user: they start again as someone new.
        $this->identity($provider, $sub)->delete();

        return $this->create($provider, $sub, $model);
    }

    /**
     * A new, empty user for the person. Two first sign ins at once both
     * create one; the identity row decides which stays.
     *
     * @param  class-string<Authenticatable&Model>  $model
     */
    private function create(Provider $provider, string $sub, string $model): Authenticatable&Model
    {
        return $this->db->transaction(function () use ($provider, $sub, $model) {
            $user = $model::query()->create();
            $now = $this->clock->now();

            $claimed = $this->identities()->insertOrIgnore([
                'issuer' => $provider->issuer,
                'sub' => $sub,
                'user_id' => (string) $user->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($claimed === 1) {
                return $user;
            }

            $user->delete();

            return $model::query()->findOrFail($this->idOf($provider, $sub));
        });
    }

    /** The key of the person's user, if they ever signed in. */
    public function idOf(Provider $provider, string $sub): int|string|null
    {
        $column = $this->subjectColumn();

        if ($column !== null) {
            return $this->model()::query()->where($column, $sub)->first()?->getKey();
        }

        return $this->identity($provider, $sub)->value('user_id');
    }

    private function identity(Provider $provider, string $sub): Builder
    {
        return $this->identities()->where('issuer', $provider->issuer)->where('sub', $sub);
    }

    private function identities(): Builder
    {
        return $this->db->table((string) $this->config->get('lanyard-connect.tables.identities'));
    }

    private function subjectColumn(): ?string
    {
        $column = $this->config->get('lanyard-connect.users.subject_column');

        if ($column !== null && count($this->providers->names()) > 1) {
            throw ConnectMisconfigured::subjectColumnWithSeveralProviders();
        }

        return $column;
    }

    /** @return class-string<Authenticatable&Model> */
    private function model(): string
    {
        $model = $this->config->get('lanyard-connect.users.model')
            ?? $this->config->get('auth.providers.'.$this->config->get('auth.guards.web.provider').'.model');

        if (! is_string($model) || ! is_a($model, Model::class, true) || ! is_a($model, Authenticatable::class, true)) {
            throw ConnectMisconfigured::noUserModel();
        }

        return $model;
    }
}

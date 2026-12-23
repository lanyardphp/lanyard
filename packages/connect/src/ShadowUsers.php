<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * The app's own user for each person: nothing but the provider's subject,
 * or a user the app already had that the person linked. Kept per (issuer,
 * sub) in sso_identities (lanyard-connect.tables), or, for an app with one
 * provider, in a column of the users table (users.subject_column).
 *
 * @internal
 */
final readonly class ShadowUsers
{
    public function __construct(
        private DatabaseManager $db,
        private Repository $config,
        private ClockInterface $clock,
        private Providers $providers,
    ) {}

    /**
     * The person's user: the one their subject is linked to, else the
     * existing one their verified email links them to (linkedByEmail()),
     * else one created empty on their first sign in.
     *
     * @param  array<string, mixed>  $claims  the sign in's
     */
    public function for(Provider $provider, string $sub, array $claims = []): Authenticatable&Model
    {
        return $this->linkedUser($provider, $sub)
            ?? $this->linkedByEmail($provider, $sub, $claims)
            ?? $this->create($provider, $sub, $this->model());
    }

    /**
     * Link the person's subject to a user the app already has (a signed-in
     * user connecting their SSO identity). False when the subject belongs to
     * another user, or this user to another person of the provider; linking
     * the same pair again is true.
     */
    public function link(Provider $provider, string $sub, Authenticatable&Model $user): bool
    {
        $linked = $this->linkedUser($provider, $sub);

        if ($linked !== null) {
            return $linked->is($user);
        }

        $column = $this->subjectColumn();

        if ($column !== null) {
            try {
                return $user->newQuery()->whereKey($user->getKey())->whereNull($column)->update([$column => $sub]) === 1;
            } catch (UniqueConstraintViolationException) {
                return false;
            }
        }

        $now = $this->clock->now();

        // The unique indexes decide: (issuer, sub) one user per person, (issuer, user_id) one person per user.
        $inserted = $this->identities()->insertOrIgnore([
            'issuer' => $provider->issuer,
            'sub' => $sub,
            'user_id' => (string) $user->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $inserted === 1 || (string) $this->idOf($provider, $sub) === (string) $user->getKey();
    }

    /** The user the subject is linked to. A link to a user the app deleted is forgotten: they start again as someone new. */
    private function linkedUser(Provider $provider, string $sub): (Authenticatable&Model)|null
    {
        $known = $this->idOf($provider, $sub);
        $user = $known === null ? null : $this->model()::query()->find($known);

        if ($known !== null && $user === null) {
            $this->identity($provider, $sub)->delete();
        }

        return $user;
    }

    /**
     * The existing user with exactly the person's email, now linked to them,
     * when the provider may link by a verified email (link_by_verified_email)
     * and the app asked for the email scope (mayLinkByEmail() for the user).
     *
     * @param  array<string, mixed>  $claims
     */
    private function linkedByEmail(Provider $provider, string $sub, array $claims): (Authenticatable&Model)|null
    {
        $email = $claims['email'] ?? null;

        if (! $provider->linksByVerifiedEmail || ! in_array('email', $provider->scopes, true) || ($claims['email_verified'] ?? null) !== true || ! is_string($email) || $email === '') {
            return null;
        }

        $column = (string) $this->config->get('lanyard-connect.users.email_column', 'email');
        $users = $this->model()::query()->where($column, $email)->take(2)->get();
        $user = $users->count() === 1 ? $users->first() : null;

        // Exactly the address: MySQL's collations compare without case or accents.
        if ($user === null || $user->getAttribute($column) !== $email || ! self::mayLinkByEmail($user) || ! $this->link($provider, $sub, $user)) {
            return null;
        }

        return $user;
    }

    /**
     * No password, since whoever set one may have claimed the address before
     * its owner came, and an address the user verified here (MustVerifyEmail).
     */
    private static function mayLinkByEmail(Authenticatable $user): bool
    {
        return blank($user->getAuthPassword()) && $user instanceof MustVerifyEmail && $user->hasVerifiedEmail();
    }

    /**
     * Disconnect the user from the provider: the person's next sign in with
     * it is someone new.
     *
     * @return string|null the subject that was linked; null when none was
     */
    public function unlink(Provider $provider, Authenticatable&Model $user): ?string
    {
        $column = $this->subjectColumn();

        if ($column !== null) {
            return $this->emptySubjectColumn($column, $user);
        }

        $identity = fn () => $this->identities()->where('issuer', $provider->issuer)->where('user_id', (string) $user->getKey());
        $sub = $identity()->value('sub');
        $identity()->delete();

        return $sub === null ? null : (string) $sub;
    }

    /**
     * Disconnect the user from every provider, configured or not. A user of
     * another table (another model, or the user model's subclass on a table
     * of its own) is someone else, whatever their ID, and has none.
     *
     * @return array<string, string> the subjects that were linked, by the name of their provider; one no longer configured is left out
     */
    public function unlinkAll(Authenticatable&Model $user): array
    {
        if (! $this->isOfUserModel($user)) {
            return [];
        }

        $column = $this->subjectColumn();

        if ($column !== null) {
            $sub = $this->emptySubjectColumn($column, $user);

            return $sub === null ? [] : [$this->providers->defaultName() => $sub];
        }

        $identities = fn () => $this->identities()->where('user_id', (string) $user->getKey());
        $subs = [];

        foreach ($identities()->get(['issuer', 'sub']) as $identity) {
            $provider = $this->providers->nameOfIssuer((string) $identity->issuer);

            if ($provider !== null) {
                $subs[$provider] = (string) $identity->sub;
            }
        }

        $identities()->delete();

        return $subs;
    }

    /** A record of the user model: an instance of it (a subclass too) on its connection and table. */
    private function isOfUserModel(Model $user): bool
    {
        $model = $this->model();
        $users = new $model;

        return $user instanceof $users
            && $user->getConnection()->getName() === $users->getConnection()->getName()
            && $user->getTable() === $users->getTable();
    }

    /** @return string|null the subject the column held */
    private function emptySubjectColumn(string $column, Authenticatable&Model $user): ?string
    {
        $sub = $user->newQuery()->whereKey($user->getKey())->value($column);
        $user->newQuery()->whereKey($user->getKey())->update([$column => null]);

        return $sub === null ? null : (string) $sub;
    }

    /**
     * The issuers of the providers the user is linked to.
     *
     * @return list<string>
     */
    public function issuersOf(Authenticatable&Model $user): array
    {
        $column = $this->subjectColumn();

        if ($column !== null) {
            return $user->newQuery()->whereKey($user->getKey())->whereNotNull($column)->exists() ? [$this->providers->named()->issuer] : [];
        }

        return array_values(array_map(strval(...), $this->identities()->where('user_id', (string) $user->getKey())->pluck('issuer')->all()));
    }

    /**
     * A new, empty user for the person. Two first sign ins at once both
     * create one; the identity row decides which stays.
     *
     * @param  class-string<Authenticatable&Model>  $model
     */
    private function create(Provider $provider, string $sub, string $model): Authenticatable&Model
    {
        $column = $this->subjectColumn();

        if ($column !== null) {
            return $model::query()->firstOrCreate([$column => $sub]);
        }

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

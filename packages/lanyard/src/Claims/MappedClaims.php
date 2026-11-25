<?php

namespace Lanyard\Claims;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The claims a client maps to paths on the host's user model, released with the
 * profile scope (UserClaims). A path starts at an attribute or accessor the
 * model doesn't hide and goes on only into arrays, never through a relation, a
 * model or a collection, and only a scalar or a list of scalars is released. A
 * map is checked when it's set, against the guard's Eloquent model, and every
 * claim again on the person's model each time it's read, a segment at a time:
 * data_get() would follow a relation, and $hidden only hides an attribute from
 * serialisation.
 */
final readonly class MappedClaims
{
    private const string NAME_FORMAT = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * Names a client can't map, besides the standard claims the scopes ask
     * for (UserClaims::BY_SCOPE): RFC 7519 4.1's; OIDC Core 2's and the
     * hashes and sid, 5.1's not in a scope here, and 5.6.2's; and those
     * protocols and Lanyard put in tokens (events, cnf, scope, client_id,
     * groups).
     */
    private const array PROTOCOL_CLAIMS = [
        'iss', 'sub', 'aud', 'exp', 'nbf', 'iat', 'jti',
        'nonce', 'acr', 'amr', 'auth_time', 'azp', 'at_hash', 'c_hash', 's_hash', 'sid',
        'address', 'phone_number', 'phone_number_verified', '_claim_names', '_claim_sources',
        'events', 'cnf', 'scope', 'client_id', 'groups',
    ];

    /** Never released, hidden or not, beside the model's own password and remember-me token columns. */
    private const array SECRETS = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    /** The casts that give an array, the only thing a path goes on into. */
    private const array ARRAY_CASTS = ['array', 'json', 'json:unicode', 'encrypted:array', 'encrypted:json'];

    public function __construct(private AuthManager $auth, private Repository $config) {}

    /**
     * @param  array<string, string>  $map  claim name => path
     *
     * @throws ValidationException naming the first claim refused, under "claims"
     */
    public function check(array $map): void
    {
        if ($map === []) {
            return;
        }

        $model = $this->model();
        $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());

        foreach ($map as $name => $path) {
            $refusal = self::nameRefusal((string) $name) ?: self::pathRefusal($model, $path, $columns);

            if ($refusal !== '') {
                throw ValidationException::withMessages(['claims' => "The claim \"{$name}\" can't be mapped to \"{$path}\" (claims): {$refusal}."]);
            }
        }
    }

    /**
     * The claims of the map the person has a releasable value for, each
     * checked again on their model as it is now.
     *
     * @param  array<string, string>  $map  claim name => path
     * @return array<string, scalar|list<scalar>>
     */
    public function of(Authenticatable $user, array $map): array
    {
        if (! $user instanceof Model) {
            return [];
        }

        $attributes = array_keys($user->getAttributes());
        $claims = [];

        foreach ($map as $name => $path) {
            if (self::nameRefusal((string) $name) !== '' || self::pathRefusal($user, $path, $attributes) !== '') {
                continue;
            }

            $value = self::read($user, explode('.', $path));

            if (self::isReleasable($value)) {
                $claims[$name] = $value;
            }
        }

        return $claims;
    }

    /** Whether a client can map a claim by this name: never a registered, protocol or standard claim's. */
    public static function mayMap(string $name): bool
    {
        return self::nameRefusal($name) === '';
    }

    /** Why a client can't map a claim by this name, or '' when it can. */
    private static function nameRefusal(string $name): string
    {
        if (in_array($name, [...self::PROTOCOL_CLAIMS, ...Arr::flatten(UserClaims::BY_SCOPE)], true)) {
            return 'it is a registered, protocol or standard claim';
        }

        if (preg_match(self::NAME_FORMAT, $name) !== 1) {
            return 'a claim\'s name is 1 to 64 lowercase letters, digits and underscores, starting with a letter';
        }

        return '';
    }

    /**
     * Why the path can't be read from the model, or '' when it can.
     *
     * @param  list<string>  $attributes  those the model has: its table's columns when a map is set, those it holds when a claim is read
     */
    private static function pathRefusal(Model $model, string $path, array $attributes): string
    {
        $segments = explode('.', $path);
        $attribute = $segments[0];
        $class = $model::class;

        return match (true) {
            str_contains($path, '*') => 'a path has no "*"',
            in_array('', $segments, true) => 'a path has no empty segment',
            self::isAmong($attribute, self::secrets($model)) => "\"{$attribute}\" is never released",
            self::isHidden($model, $attribute) => "\"{$attribute}\" is hidden on {$class}",
            ! in_array($attribute, $attributes, true) && ! self::hasAccessor($model, $attribute) => $model->isRelation($attribute)
                ? "\"{$attribute}\" is a relation of {$class}, and a path never goes through one"
                : "\"{$attribute}\" is neither an attribute nor an accessor of {$class}",
            count($segments) > 1 && ! $model->hasCast($attribute, self::ARRAY_CASTS) => "a path goes on only into an array or JSON cast, and \"{$attribute}\" isn't one on {$class}",
            default => '',
        };
    }

    /**
     * The value at the path: the attribute (through its accessor and cast,
     * never a relation), then a key of an array at each segment after it.
     *
     * @param  non-empty-list<string>  $segments
     */
    private static function read(Model $user, array $segments): mixed
    {
        $value = $user->getAttributeValue(array_shift($segments));

        foreach ($segments as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }

    private static function isReleasable(mixed $value): bool
    {
        if (is_scalar($value)) {
            return true;
        }

        return is_array($value) && array_is_list($value) && array_filter($value, fn (mixed $item) => ! is_scalar($item)) === [];
    }

    /** @return list<string> */
    private static function secrets(Model $model): array
    {
        return $model instanceof Authenticatable
            ? [...self::SECRETS, $model->getAuthPasswordName(), $model->getRememberTokenName()]
            : self::SECRETS;
    }

    /** Left out when the model is serialised, as Laravel decides it: outside $visible when it lists any, or in $hidden. */
    private static function isHidden(Model $model, string $attribute): bool
    {
        if ($model->getVisible() !== [] && ! self::isAmong($attribute, $model->getVisible())) {
            return true;
        }

        return self::isAmong($attribute, $model->getHidden());
    }

    private static function hasAccessor(Model $model, string $attribute): bool
    {
        return $model->hasGetMutator($attribute) || $model->hasAttributeGetMutator($attribute);
    }

    /**
     * As Laravel finds an accessor: by the name's studly case
     * (get{Studly}Attribute(), or the camel-case Attribute method), in a
     * method name PHP matches whatever its case, so "Password",
     * "recoveryHint" and "_recovery_hint" reach what "password" and
     * "recovery_hint" do.
     *
     * @param  array<string>  $names
     */
    private static function isAmong(string $attribute, array $names): bool
    {
        $asAccessor = fn (string $name) => strtolower(Str::studly($name));

        return in_array($asAccessor($attribute), array_map($asAccessor, $names), true);
    }

    /** @throws ValidationException when the guard's people don't come from an Eloquent model */
    private function model(): Model
    {
        $guard = (string) $this->config->get('lanyard.guard');
        $provider = $this->config->get("auth.guards.{$guard}.provider");
        $people = $this->auth->createUserProvider(is_string($provider) ? $provider : null);

        if (! $people instanceof EloquentUserProvider) {
            throw ValidationException::withMessages(['claims' => "Mapped claims (claims) are read from an Eloquent user model, and the user provider of Lanyard's guard \"{$guard}\" (lanyard.guard) isn't Eloquent."]);
        }

        return $people->createModel();
    }
}

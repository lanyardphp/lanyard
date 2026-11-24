<?php

namespace Lanyard\Claims;

use Closure;
use InvalidArgumentException;
use JsonException;
use Lanyard\Consent\Consents;
use Lanyard\Models\Client;

/**
 * The claims request parameter (OIDC Core 5.5): single claims asked for in
 * the ID token or from userinfo, on top of what the scopes ask for. Each is
 * asked for in the default manner (null) or with "essential", "value" or
 * "values" (5.5.1). Members it doesn't know are ignored, as 5.5 says.
 */
final readonly class ClaimsRequest
{
    public const string ID_TOKEN = 'id_token';

    public const string USERINFO = 'userinfo';

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $claims  by location, then claim name: its request
     */
    private function __construct(private array $claims) {}

    /** @throws InvalidArgumentException when it isn't a claims request */
    public static function parse(mixed $parameter): self
    {
        if ($parameter === null) {
            return new self([]);
        }

        try {
            $decoded = json_decode(is_string($parameter) ? $parameter : '', true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The claims parameter is not JSON.');
        }

        return self::fromArray(is_array($decoded) ? $decoded : throw new InvalidArgumentException('The claims parameter is not a JSON object.'));
    }

    /**
     * @param  array<mixed>  $claims  as parse() reads it, or toArray() gave it
     *
     * @throws InvalidArgumentException when it isn't a claims request
     */
    public static function fromArray(array $claims): self
    {
        if (array_is_list($claims) && $claims !== []) {
            throw new InvalidArgumentException('The claims parameter is not a JSON object.');
        }

        $locations = [];

        foreach ([self::USERINFO, self::ID_TOKEN] as $location) {
            $locations[$location] = self::individualRequests($claims[$location] ?? [], $location);
        }

        return new self(array_filter($locations));
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public function toArray(): array
    {
        return $this->claims;
    }

    /** @return array<string, array<string, mixed>> claim name => its request */
    public function in(string $location): array
    {
        return $this->claims[$location] ?? [];
    }

    /**
     * Only the claims the client may have with the scopes it's registered
     * for (UserClaims::mayGoTo()); a third party's only with those of them
     * this request asks for, which its consent covers (Consents): the
     * consent page lists scopes, not single claims.
     *
     * @param  list<string>  $requested  the scopes this request asks for
     */
    public function forClient(Client $client, array $requested): self
    {
        $scopes = Consents::isThirdParty($client) ? array_values(array_intersect($requested, $client->scopes)) : $client->scopes;

        return new self(array_filter(array_map(
            fn (array $requests) => array_filter($requests, fn (string $claim) => UserClaims::mayGoTo($claim, $client, $scopes), ARRAY_FILTER_USE_KEY),
            $this->claims,
        )));
    }

    /**
     * Whether the subject is the one every request for sub asks for: a
     * mismatch fails the request (5.5.1). The subject is only looked up
     * when something asks for it, and null (the person has none at the
     * client yet) is no value a request asks for.
     *
     * @param  Closure(): ?string  $subject
     */
    public function acceptsSubject(Closure $subject): bool
    {
        foreach ($this->claims as $requests) {
            if (! isset($requests['sub'])) {
                continue;
            }

            $sub = $subject();
            $asksForOne = array_key_exists('value', $requests['sub']) || array_key_exists('values', $requests['sub']);

            if ($sub === null ? $asksForOne : ! self::matches($sub, $requests['sub'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The acr values the ID token has to carry one of (5.5.1.1): asked for
     * as essential, with a value or values. None when acr isn't essential.
     *
     * @return list<mixed>
     */
    public function essentialAcrValues(): array
    {
        $acr = $this->in(self::ID_TOKEN)['acr'] ?? [];

        if (($acr['essential'] ?? false) !== true) {
            return [];
        }

        return array_key_exists('value', $acr) ? [$acr['value']] : $acr['values'] ?? [];
    }

    /**
     * Whether a claim's value is one its request asks for: any value when it
     * asks for none, "an equality comparison" otherwise (5.5.1).
     *
     * @param  array<string, mixed>  $request
     */
    public static function matches(mixed $value, array $request): bool
    {
        if (array_key_exists('value', $request)) {
            return $value === $request['value'];
        }

        return ! isset($request['values']) || in_array($value, (array) $request['values'], true);
    }

    /** @return array<string, array<string, mixed>> */
    private static function individualRequests(mixed $requests, string $location): array
    {
        if (! is_array($requests) || (array_is_list($requests) && $requests !== [])) {
            throw new InvalidArgumentException("The claims parameter's {$location} member is not a JSON object.");
        }

        $individual = [];

        foreach ($requests as $claim => $request) {
            $individual[(string) $claim] = self::individualRequest($request, (string) $claim);
        }

        return $individual;
    }

    /**
     * Null asks in the default manner; an object can say more (5.5.1).
     *
     * @return array<string, mixed>
     */
    private static function individualRequest(mixed $request, string $claim): array
    {
        if ($request === null) {
            return [];
        }

        if (! is_array($request) || (array_is_list($request) && $request !== [])) {
            throw new InvalidArgumentException("The request for {$claim} is neither null nor a JSON object.");
        }

        if (isset($request['essential']) && ! is_bool($request['essential'])) {
            throw new InvalidArgumentException("essential for {$claim} is not true or false.");
        }

        if (isset($request['values']) && (! is_array($request['values']) || ! array_is_list($request['values']))) {
            throw new InvalidArgumentException("values for {$claim} is not a list.");
        }

        $values = array_key_exists('value', $request) ? [$request['value']] : $request['values'] ?? [];

        if ($claim === 'acr' && array_filter($values, fn (mixed $value) => ! is_string($value)) !== []) {
            throw new InvalidArgumentException('The acr values asked for are not all text.');
        }

        return array_intersect_key($request, array_flip(['essential', 'value', 'values']));
    }
}

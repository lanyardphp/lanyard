<?php

namespace Lanyard\Directory\Http;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lanyard\Access\Access;
use Lanyard\Claims\UserClaims;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Contracts\People;
use Lanyard\Directory\Events\DirectoryCalled;
use Lanyard\Http\BearerToken;
use Lanyard\Models\Client;
use Lanyard\Tables;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * GET {api}/users?sub[]=…: name and email for the subjects the calling
 * client asks about, but only people who signed in to that client (their
 * grants) and may still use it (Access), by the subject that client knows
 * them by, and only the claims of scopes both registered for the client and
 * granted at the person's latest sign in there (null otherwise; assumed
 * choice 19). Anything else is left out without saying why, so a former
 * member is as invisible as a deleted person. Exact matches only, no
 * search, and a batch is capped (lanyard-directory.max_batch), so there's
 * nothing to page through.
 */
final readonly class UsersController
{
    /** The scopes whose claims a lookup may tell a client: name and email. */
    private const array SCOPES = ['email', 'profile'];

    public function __construct(
        private BearerToken $tokens,
        private Clients $clients,
        private Access $access,
        private People $people,
        private ClaimsResolver $claims,
        private Validation $validation,
        private Repository $config,
        private DatabaseManager $db,
        private Tables $tables,
        private ResponseFactory $responses,
    ) {}

    public function __invoke(Request $request, Events $events): JsonResponse
    {
        // The route's AuthenticateClientToken has checked the token.
        $client = $this->clients->find($this->tokens->of($request)->client_id ?? '') ?? throw new HttpException(401);

        $validator = $this->validation->make($request->all(), [
            'sub' => ['bail', 'required', 'array', 'list', 'max:'.$this->config->get('lanyard-directory.max_batch')],
            'sub.*' => ['bail', 'required', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return Problem::invalid($validator);
        }

        /** @var list<string> $subs */
        $subs = $validator->validated()['sub'];

        $grants = $this->db->table($this->tables->name('grants'))
            ->where('client_id', $client->id)
            ->whereIn('sub', array_unique($subs))
            ->whereIn('user_id', $this->access->peopleWhoMayUse($client))
            ->orderBy('id')
            ->get(['sub', 'user_id', 'scopes']);

        $found = $this->people->findMany(array_values($grants->map(fn (object $grant): string => $grant->user_id)->all()));

        $data = $grants->filter(fn (object $grant) => isset($found[$grant->user_id]))
            ->map(function (object $grant) use ($client, $found): array {
                $scopes = self::scopesToTell($client, $grant->scopes);

                return self::entry($grant->sub, $this->claims->claims($found[$grant->user_id], $client, $scopes), $client, $scopes);
            })
            ->values();

        $events->dispatch(new DirectoryCalled($client->id, $client->name, 'lookup', ['asked' => count($subs), 'found' => $data->count()]));

        return $this->responses->json(['data' => $data], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * Those of SCOPES both registered for the client and granted at the
     * person's latest sign in there: least privilege.
     *
     * @param  string|null  $grantScopes  the grant's scopes as stored, null for none beyond openid
     * @return list<string>
     */
    private static function scopesToTell(Client $client, ?string $grantScopes): array
    {
        $granted = (array) json_decode($grantScopes ?? '[]', true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_filter(self::SCOPES, fn (string $scope) => $client->hasScope($scope) && in_array($scope, $granted, true)));
    }

    /**
     * @param  array<string, mixed>  $claims  what the resolver has, which may be more than the scopes give
     * @param  list<string>  $scopes
     * @return array{sub: string, name: mixed, email: mixed}
     */
    private static function entry(string $sub, array $claims, Client $client, array $scopes): array
    {
        $told = fn (string $claim): mixed => UserClaims::mayGoTo($claim, $client, $scopes) ? $claims[$claim] ?? null : null;

        return ['sub' => $sub, 'name' => $told('name'), 'email' => $told('email')];
    }
}

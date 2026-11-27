<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Live;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Admin\Ability;
use Lanyard\Admin\RoleScope;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\Minimums;
use Lanyard\Clients\ClientKind;
use Lanyard\Clients\Clients;
use Lanyard\Consent\Consents;
use Lanyard\Contracts\Assurance;
use Lanyard\Lanyard;
use Lanyard\Models\Client;
use Lanyard\Models\SigningKey;
use Lanyard\Models\Stream;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;

/**
 * The console's apps list: every app with its kind, minimum level, who may
 * use it, how it hears that someone signed out and when someone last signed
 * in, filtered by kind, beside the access requests waiting for this admin
 * and the signing key. Agents lists the apps known by their metadata
 * document the same way.
 *
 * @internal
 */
final class AppsController extends Controller
{
    public function __construct(
        private readonly Clients $clients,
        private readonly Consents $consents,
        private readonly ConsoleAuthorizer $authorizer,
        private readonly Assurance $assurance,
    ) {}

    public function index(Request $request, AccessRequests $requests, SigningKeys $keys): Response
    {
        $adminId = (string) $request->user()->getAuthIdentifier();
        $kind = ClientKind::tryFrom((string) $request->query('kind'));
        $all = $this->clients->all();

        return Inertia::render('admin/apps', [
            'agents' => false,
            'kind' => $kind?->value,
            'counts' => ['all' => $all->count(), ...$all->countBy(fn (Client $client) => ClientKind::of($client)->value)],
            'apps' => $this->rows($kind === null ? $all : $this->clients->all($kind)),
            'waiting' => $this->waiting($requests, $adminId),
            'signingKey' => $this->signingKey($keys),
            'canAddApp' => $this->authorizer->allows($adminId, Ability::RegisterApps),
        ]);
    }

    public function agents(): Response
    {
        return Inertia::render('admin/apps', [
            'agents' => true,
            'apps' => $this->rows($this->clients->all(ClientKind::MetadataDocument)),
        ]);
    }

    /**
     * @param  Collection<int, Client>  $clients
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $clients): array
    {
        $ids = $clients->modelKeys();
        $assignments = ClientAssignment::query()->with('group')->whereIn('client_id', $ids)->tap(new Live(Date::now()))->get()->groupBy('client_id');
        $streams = Stream::query()->whereIn('client_id', $ids)->pluck('status', 'client_id');
        $lastSignIns = DB::table(Lanyard::table('grants'))->whereIn('client_id', $ids)->groupBy('client_id')
            ->selectRaw('client_id, max(updated_at) as signed_in_at')->pluck('signed_in_at', 'client_id');
        $allowed = $this->consents->peopleAllowing();
        $levels = AcrLevels::of($this->assurance);
        $floor = config(Minimums::MINIMUM_ACR) ?? $levels->weakest();

        return array_values($clients->map(function (Client $client) use ($assignments, $streams, $lastSignIns, $allowed, $levels, $floor) {
            // A client's own minimum only ever raises the provider's.
            $level = $client->min_acr !== null && $levels->meets($client->min_acr, $floor) ? $client->min_acr : $floor;

            return [
                'id' => $client->id,
                'name' => $client->name,
                'host' => $client->metadataDocumentHost() === null
                    ? (parse_url($client->redirect_uris[0] ?? '', PHP_URL_HOST) ?: null)
                    : "agent · {$client->metadataDocumentHost()}",
                'kind' => match (true) {
                    $client->metadata_document => 'Metadata document',
                    $client->confidential() => 'Confidential',
                    default => 'Public, with PKCE',
                },
                'retired' => $client->revoked,
                'retiredAt' => $client->revoked_at?->toIso8601String(),
                'minimumLevel' => $level,
                'minimumRaised' => $level !== $levels->weakest(),
                'access' => $this->access($client, $assignments->get($client->id, new Collection), $allowed[$client->id] ?? 0),
                'signals' => $client->revoked ? null : $this->signals($client, $streams[$client->id] ?? null),
                'lastSignInAt' => isset($lastSignIns[$client->id]) ? Date::parse($lastSignIns[$client->id])->toIso8601String() : null,
            ];
        })->all());
    }

    /** @param  Collection<int, ClientAssignment>  $assignments  its live ones */
    private function access(Client $client, Collection $assignments, int $allowed): string
    {
        if ($client->revoked) {
            return 'Nobody';
        }

        if ($client->metadata_document) {
            return "Asked per person · {$allowed} allowed";
        }

        if ($client->access === ClientAccess::Everyone) {
            return 'Everyone';
        }

        $people = $assignments->whereNotNull('user_id')->count();
        $who = [
            ...$assignments->pluck('group.display_name')->filter(),
            ...($people === 0 ? [] : [$people === 1 ? '1 person' : "{$people} people"]),
        ];

        return $who === [] ? 'Nobody' : implode(', ', $who);
    }

    /** How it hears that someone signed out: its security event stream, back-channel logout, its refresh tokens failing, or not at all. */
    private function signals(Client $client, ?string $stream): string
    {
        return match (true) {
            $stream === Stream::ENABLED => 'Stream on',
            $stream === Stream::PAUSED => 'Stream paused',
            $stream === Stream::DISABLED => 'Stream off',
            $client->backchannel_logout_uri !== null => 'Back-channel only',
            $client->handlesGrant('refresh_token') => 'Refresh tokens only',
            default => 'None',
        };
    }

    /** @return list<array{name: string, app: string, at: string|null}> the newest five access requests waiting for a decision this admin may make */
    private function waiting(AccessRequests $requests, string $adminId): array
    {
        // One allows() per request waiting: fine for a short queue, per app if it grows long.
        $waiting = $requests->listPending()->reverse()
            ->filter(fn (AccessRequest $request) => $this->authorizer->allows($adminId, Ability::DecideAccessRequests, RoleScope::client($request->client_id)))
            ->take(5);
        $names = User::query()->whereKey($waiting->pluck('user_id'))->pluck('name', 'id');

        return array_values($waiting->map(fn (AccessRequest $request) => [
            'name' => (string) ($names[$request->user_id] ?? $request->user_id),
            'app' => $request->client->name,
            'at' => $request->created_at?->toIso8601String(),
        ])->all());
    }

    /** @return array{kid: string, rotatedAt: string|null}|null the key signing now, and when the one before it was retired */
    private function signingKey(SigningKeys $keys): ?array
    {
        $published = $keys->published();
        $current = $published->first(fn (SigningKey $key) => $key->state === SigningKeyState::Current);

        return $current === null ? null : [
            'kid' => $current->kid,
            'rotatedAt' => $published->max(fn (SigningKey $key) => $key->retired_at)?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ResponseFactory;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Live;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\Ability;
use Lanyard\Admin\RoleScope;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\Minimums;
use Lanyard\Audit\AuditEvent;
use Lanyard\Audit\AuditFilter;
use Lanyard\Audit\AuditLog;
use Lanyard\Audit\RecordInAuditLog;
use Lanyard\Clients\ClientKind;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Consent\Consents;
use Lanyard\Contracts\Assurance;
use Lanyard\Lanyard;
use Lanyard\Models\Client;
use Lanyard\Models\SigningKey;
use Lanyard\Models\Stream;
use Lanyard\Signing\SigningKeys;
use Lanyard\Signing\SigningKeyState;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The console's apps list: every app with its kind, minimum level, who may
 * use it, how it hears that someone signed out and when someone last signed
 * in, filtered by kind, beside the access requests waiting for this admin
 * and the signing key. Agents lists the apps known by their metadata
 * document the same way. One app's page has its tabs, and the forms that
 * register it, change its settings and who may use it, make it a new
 * secret and retire it, each change made as the admin and checked setting
 * by setting (ConsoleAuthorizer::authorizeSettings()).
 *
 * @internal
 */
final class AppsController extends Controller
{
    /** An app page's tabs, by their query value; the first is the default. */
    private const array TABS = ['overview', 'access', 'sign-in', 'signals', 'activity'];

    /** How long, in hours, a replaced secret may keep working: not at all, an hour, a day or a week. */
    private const array OVERLAPS = [0, 1, 24, 168];

    public function __construct(
        private readonly Clients $clients,
        private readonly Consents $consents,
        private readonly ConsoleAuthorizer $authorizer,
        private readonly Assurance $assurance,
        private readonly ResponseFactory $inertia,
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

    public function show(Request $request, string $client, AuditLog $audit, Groups $groups): Response
    {
        $app = $this->client($client);
        $adminId = (string) $request->user()->getAuthIdentifier();
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : self::TABS[0];
        $assignments = ClientAssignment::query()->with('group')->where('client_id', $app->id)->tap(new Live(Date::now()))->orderBy('id')->get();
        $people = User::query()->whereKey($assignments->pluck('user_id')->filter())->pluck('name', 'id');
        $stream = Stream::query()->where('client_id', $app->id)->first();
        $may = fn (Ability $ability) => ! $app->revoked && $this->authorizer->allows($adminId, $ability, RoleScope::client($app->id));
        $manageAccess = $may(Ability::ManageAppAccess);

        return Inertia::render('admin/apps/show', [
            'tab' => $tab,
            'app' => [
                ...$this->rows(new Collection([$app]))[0],
                'confidential' => $app->confidential(),
                'metadataDocument' => $app->metadata_document,
                'redirectUris' => $app->redirect_uris,
                'postLogoutRedirectUris' => $app->post_logout_redirect_uris,
                'backchannelLogoutUri' => $app->backchannel_logout_uri,
                'scopes' => $app->scopes,
                'claims' => array_map(fn (string $claim, string $path) => ['claim' => $claim, 'path' => $path], array_keys($app->claim_map ?? []), $app->claim_map ?? []),
                'sector' => $app->sector,
                'minAcr' => $app->min_acr,
                'initiateLoginUri' => $app->initiate_login_uri,
                'refreshTokens' => $app->handlesGrant('refresh_token'),
                'firstParty' => $app->first_party,
                'everyone' => $app->access === ClientAccess::Everyone,
                'requestable' => $app->requestable,
                'previousSecretUntil' => $app->previous_secret_expires_at?->toIso8601String(),
            ],
            'levels' => AcrLevels::of($this->assurance)->all(),
            'who' => [
                'groups' => array_values($assignments->whereNotNull('group_id')->map(fn (ClientAssignment $assignment) => [
                    'id' => $assignment->group_id,
                    'name' => (string) $assignment->group?->display_name,
                    'until' => $assignment->expires_at?->toIso8601String(),
                ])->all()),
                'people' => array_values($assignments->whereNotNull('user_id')->map(fn (ClientAssignment $assignment) => [
                    'id' => $assignment->user_id,
                    'name' => (string) ($people[$assignment->user_id] ?? $assignment->user_id),
                    'until' => $assignment->expires_at?->toIso8601String(),
                    // Nobody takes their own access away, and only an owner an admin's.
                    'canRemove' => $manageAccess && $this->authorizer->allows($adminId, Ability::ManageAppAccess, RoleScope::client($app->id), (string) $assignment->user_id),
                ])->all()),
            ],
            // What the admin may give access to, by display name.
            'groups' => $manageAccess && ! $app->metadata_document
                ? array_values($groups->all()->sortBy('display_name', SORT_STRING | SORT_FLAG_CASE)->map(fn (Group $group) => ['id' => $group->id, 'displayName' => $group->display_name])->all())
                : [],
            'waiting' => AccessRequest::query()->pending()->where('client_id', $app->id)->count(),
            'stream' => $stream === null ? null : [
                'status' => $this->signals($app, $stream->status),
                'delivery' => $stream->delivery_method === Stream::PUSH ? 'Push' : 'Poll',
                'endpointUrl' => $stream->endpoint_url,
                'events' => array_map(fn (string $event) => Str::afterLast($event, '/'), $stream->events_delivered),
            ],
            'deliveries' => $this->deliveries($audit, $app),
            'activity' => $tab === 'activity' ? $this->activity($audit, $app) : [],
            'can' => [
                'changeSettings' => $may(Ability::ChangeAppSettings),
                'manageAccess' => $manageAccess,
                'makeFirstParty' => $may(Ability::MakeAppFirstParty),
                'rotateSecret' => $app->confidential() && $may(Ability::ChangeAppSettings),
                'retire' => $may(Ability::RetireApps),
            ],
        ]);
    }

    /**
     * Register an app, as lanyard:client does: assigned only (an access
     * admin opens it), first party unless asked to have people consent. A
     * confidential app's secret is shown once, in this response.
     */
    public function store(Request $request, ClientRegistrations $registrations, DatabaseManager $db): HttpResponse
    {
        $adminId = (string) $request->user()->getAuthIdentifier();
        $given = $request->validate([
            'name' => ['required', 'string'],
            'public' => ['boolean'],
            'redirect_uris' => ['required', 'string'],
            'post_logout_redirect_uris' => ['nullable', 'string'],
            'backchannel_logout_uri' => ['nullable', 'string'],
            'third_party' => ['boolean'],
        ]);
        $settings = $request->boolean('third_party') ? ['first_party' => false] : [];

        try {
            $registration = $registrations->make(
                name: $given['name'],
                redirectUris: self::lines($given['redirect_uris']),
                postLogoutRedirectUris: self::lines($given['post_logout_redirect_uris'] ?? ''),
                backchannelLogoutUri: $given['backchannel_logout_uri'] ?? null,
                public: $request->boolean('public'),
            );
            $this->authorizer->authorizeSettings($adminId, $registration->id, $settings);
            // One transaction, so a refused setting leaves no app behind.
            $app = $db->transaction(function () use ($registration, $settings, $adminId) {
                $app = $this->clients->register($registration, $adminId);
                $this->clients->applySettings($app, $settings, actorId: $adminId);

                return $app;
            });
        } catch (ValidationException $refusal) {
            throw self::byField($refusal);
        }

        if ($registration->secret === null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$app->name} is registered."]);

            return to_route('admin.apps.show', $app->id);
        }

        return $this->shownOnce($request, $app, $registration->secret, created: true);
    }

    /** Who may use the app and whether others may ask, an access admin's. */
    public function updateAccess(Request $request, string $client): RedirectResponse
    {
        $app = $this->client($client);
        $request->validate(['access' => ['required', Rule::enum(ClientAccess::class)], 'requestable' => ['boolean']]);

        ['losing' => $losing] = $this->change($request, $app, [
            'access' => ClientAccess::from((string) $request->input('access')),
            'requestable' => $request->boolean('requestable'),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $losing === [] ? 'Saved.' : 'Saved, and '.self::people(count($losing))." signed out of {$app->name}."]);

        return to_route('admin.apps.show', ['client' => $app->id, 'tab' => 'access']);
    }

    /**
     * Its minimum level, applied now if asked, and for an app an operator
     * registered where the launcher opens it, refresh tokens and whether
     * people are asked to consent (a metadata document says those itself).
     */
    public function updateSettings(Request $request, string $client): RedirectResponse
    {
        $app = $this->client($client);
        $request->validate([
            'min_acr' => ['nullable', 'string'],
            'apply_now' => ['boolean'],
            'initiate_login_uri' => ['nullable', 'string'],
            'refresh_tokens' => ['boolean'],
            'third_party' => ['boolean'],
            'loaded' => ['array'],
            'loaded.min_acr' => ['nullable', 'string'],
            'loaded.initiate_login_uri' => ['nullable', 'string'],
            'loaded.refresh_tokens' => ['boolean'],
            'loaded.third_party' => ['boolean'],
        ]);
        $applyNow = $request->boolean('apply_now');
        // The settings as given, or under $at as the form loaded with them.
        $read = fn (string $at = '') => [
            'min_acr' => $request->input("{$at}min_acr"),
            ...($app->metadata_document ? [] : [
                'initiate_login_uri' => $request->input("{$at}initiate_login_uri"),
                'refresh_tokens' => $request->boolean("{$at}refresh_tokens"),
                'first_party' => ! $request->boolean("{$at}third_party"),
            ]),
        ];

        ['signed_out' => $signedOut] = $this->change($request, $app, $read(), $applyNow, $request->has('loaded') ? $read('loaded.') : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => $applyNow ? 'Saved, and '.self::people($signedOut[$app->id] ?? 0)." signed out of {$app->name}." : 'Saved.']);

        return to_route('admin.apps.show', ['client' => $app->id, 'tab' => 'sign-in']);
    }

    /** A new secret, shown once in this response; the one it replaces stops now or after the overlap asked for. */
    public function rotateSecret(Request $request, string $client): HttpResponse
    {
        $app = $this->client($client);
        $hours = (int) $request->validate(['keep_previous_for' => ['required', Rule::in(self::OVERLAPS)]])['keep_previous_for'];

        $secret = $this->clients->rotateSecret($app, $hours === 0 ? null : CarbonInterval::hours($hours), (string) $request->user()->getAuthIdentifier());

        return $this->shownOnce($request, $app->refresh(), $secret, created: false);
    }

    public function retire(Request $request, string $client): RedirectResponse
    {
        $app = $this->client($client);

        $this->clients->retire($app, (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$app->name} is retired."]);

        return to_route('admin.apps.show', $app->id);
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
        // A retired app's requests stay pending, with nothing left to give.
        $waiting = $requests->listPending()->reverse()
            ->filter(fn (AccessRequest $request) => ! $request->client->revoked && $this->authorizer->allows($adminId, Ability::DecideAccessRequests, RoleScope::client($request->client_id)))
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

    /** The app with exactly this ID, retired or not (MySQL's collation would match it whatever its case). */
    private function client(string $id): Client
    {
        $client = Client::query()->whereKey($id)->first();

        if ($client === null || $client->id !== $id) {
            abort(404);
        }

        return $client;
    }

    /**
     * The settings given that differ from the app's, and from those the
     * form loaded with when it sent them (so a setting someone else changed
     * since stays as they left it), each checked against the admin's roles,
     * changed as the admin, with $applyNow.
     *
     * @param  array<string, mixed>  $given
     * @param  array<string, mixed>|null  $loaded  the settings as the form loaded with them, by the same names
     * @return array{losing: list<string>, signed_out: array<string, int>}
     */
    private function change(Request $request, Client $app, array $given, bool $applyNow = false, ?array $loaded = null): array
    {
        $adminId = (string) $request->user()->getAuthIdentifier();
        $current = [
            'access' => $app->access,
            'requestable' => $app->requestable,
            'min_acr' => $app->min_acr,
            'initiate_login_uri' => $app->initiate_login_uri,
            'refresh_tokens' => $app->handlesGrant('refresh_token'),
            'first_party' => $app->first_party,
        ];
        $changed = array_filter($given, fn (mixed $value, string $setting) => $value !== $current[$setting] && ($loaded === null || $value !== $loaded[$setting]), ARRAY_FILTER_USE_BOTH);

        $this->authorizer->authorizeSettings($adminId, $app->id, $changed);

        return $this->clients->applySettings($app, $changed, $applyNow, $adminId);
    }

    /**
     * A page that shows the app's secret once: in the response to the
     * request that made it, never flashed into the session, its history
     * entry encrypted and the browser told to keep none of it, at the app's
     * own URL, so reloading shows the app without it. Built here rather than
     * through Inertia::encryptHistory(), which would stay set for every
     * later response a long-lived worker renders.
     */
    private function shownOnce(Request $request, Client $app, string $secret, bool $created): HttpResponse
    {
        $page = new Response('admin/apps/secret', $this->inertia->getShared(), [
            'app' => ['id' => $app->id, 'name' => $app->name],
            'secret' => $secret,
            'created' => $created,
            'previousSecretUntil' => $app->previous_secret_expires_at?->toIso8601String(),
        ], 'app', $this->inertia->getVersion(), encryptHistory: true, urlResolver: fn () => route('admin.apps.show', $app->id, false));

        $response = $page->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** @return list<array{at: string, delivered: bool}> the newest logout tokens sent to the app, each delivered or not */
    private function deliveries(AuditLog $audit, Client $app): array
    {
        $events = $audit->page(new AuditFilter([RecordInAuditLog::LOGOUT_DELIVERED, RecordInAuditLog::LOGOUT_FAILED], clientId: $app->id), limit: 6)['events'];

        return array_map(fn (AuditEvent $event) => [
            'at' => $event->occurredAt->format(DATE_ATOM),
            'delivered' => $event->action === RecordInAuditLog::LOGOUT_DELIVERED,
        ], $events);
    }

    /** @return list<array{at: string, action: string, actor: string|null}> the app's newest audit rows, each with who made it (null: the shell or Lanyard) */
    private function activity(AuditLog $audit, Client $app): array
    {
        $events = $audit->page(new AuditFilter(clientId: $app->id))['events'];
        $names = User::query()->whereKey(array_filter(array_map(fn (AuditEvent $event) => $event->actorId, $events)))->pluck('name', 'id');

        return array_map(fn (AuditEvent $event) => [
            'at' => $event->occurredAt->format(DATE_ATOM),
            'action' => ActivityController::label($event->action),
            'actor' => $event->actorId === null ? null : (string) ($names[$event->actorId] ?? $event->actorId),
        ], $events);
    }

    /** @return list<string> a text field's lines, trimmed, without the empty ones */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/\R/', $text) ?: []), fn (string $line) => $line !== ''));
    }

    /** The refusal with each list's errors under the list's own field ("redirect_uris.1" under redirect_uris), the first kept. */
    private static function byField(ValidationException $refusal): ValidationException
    {
        $messages = [];

        foreach ($refusal->errors() as $field => $errors) {
            $messages[Str::before($field, '.')] ??= $errors[0];
        }

        return ValidationException::withMessages($messages);
    }

    private static function people(int $count): string
    {
        return match ($count) {
            0 => 'nobody',
            1 => '1 person',
            default => "{$count} people",
        };
    }
}

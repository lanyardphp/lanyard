<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Keyring\Models\Authenticator;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\Expiries;
use Lanyard\Access\Live;
use Lanyard\Access\Members;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Access\RequestState;
use Lanyard\Admin\Ability;
use Lanyard\Admin\RoleScope;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\Minimums;
use Lanyard\Contracts\Assurance;
use Lanyard\Models\Client;
use Lanyard\Support\UtcDateTime;

/**
 * The console's access requests: a chip for each state (waiting, approved,
 * declined, and ended: approved, and the access it gave has ended since),
 * a card for each with the person's reason, the app's minimum level and,
 * while it waits, the person's sign-in methods, an optional end date,
 * decline and approve. Below them the access that ends in the next 30
 * days, each with Extend. Each decision and extension is made as the admin
 * and checked over the app or group, and on the person: nobody decides or
 * extends their own, and only an owner an admin's.
 *
 * @internal
 */
final class AccessRequestsController extends Controller
{
    /** The chips, by their query value; the first is the default. */
    private const array STATES = ['waiting', 'approved', 'declined', 'ended'];

    /** How many requests a chip shows, newest first, and how much access ending soon the page lists. */
    private const int SHOWN = 100;

    /** How far ahead "Access ending soon" looks, in days. */
    private const int ENDING_WITHIN_DAYS = 30;

    public function __construct(private readonly ConsoleAuthorizer $authorizer, private readonly Assurance $assurance) {}

    public function index(Request $request): Response
    {
        $adminId = (string) $request->user()->getAuthIdentifier();
        $state = in_array($request->query('state'), self::STATES, true) ? (string) $request->query('state') : self::STATES[0];
        $now = Date::now();
        $inForce = fn (Builder $query) => $query->whereExists($this->stillAssigned($now))->whereNotExists($this->approvedSince());
        $queries = [
            // A retired app's requests stay pending, with nothing left to give.
            'waiting' => fn () => AccessRequest::query()->pending()->whereHas('client', fn (Builder $query) => $query->where('revoked', false)),
            'approved' => fn () => AccessRequest::query()->where('state', RequestState::Approved)->where($inForce),
            'declined' => fn () => AccessRequest::query()->where('state', RequestState::Denied),
            'ended' => fn () => AccessRequest::query()->where('state', RequestState::Approved)->whereNot($inForce),
        ];

        return Inertia::render('admin/requests', [
            'state' => $state,
            'counts' => array_map(fn (Closure $query) => $query()->count(), $queries),
            'requests' => $this->cards($queries[$state]()->with('client')->orderByDesc('id')->limit(self::SHOWN)->get(), $adminId),
            'ending' => $this->ending($adminId, $now),
        ]);
    }

    /** Approve a waiting request, until the moment given (the end of a day, in the viewer's zone) or for good. */
    public function approve(Request $request, string $client, string $accessRequest, AccessRequests $requests, Expiries $expiries): RedirectResponse
    {
        $asked = $this->decidable($request, $client, $accessRequest);
        $until = $this->until($request, $expiries);

        $requests->approve($asked->id, (string) $request->user()->getAuthIdentifier(), $until);

        Inertia::flash('toast', ['type' => 'success', 'message' => self::name($asked->user_id)." may use {$asked->client->name}."]);

        return back();
    }

    public function decline(Request $request, string $client, string $accessRequest, AccessRequests $requests): RedirectResponse
    {
        $asked = $this->decidable($request, $client, $accessRequest);

        $requests->deny($asked->id, (string) $request->user()->getAuthIdentifier(), null);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Declined. '.self::name($asked->user_id).' may ask again.']);

        return back();
    }

    /** A new end for the person's own assignment to the app. */
    public function extendAssignment(Request $request, string $client, string $person, Assignments $assignments, Expiries $expiries): RedirectResponse
    {
        $app = Client::query()->whereKey($client)->first() ?? abort(404);
        $until = $this->until($request, $expiries);

        if (! $assignments->setPersonExpiry($app, self::login($person), $until, (string) $request->user()->getAuthIdentifier())) {
            throw ValidationException::withMessages(['until' => 'That access has ended. Give it again from the app’s page.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => self::name($person)."’s access to {$app->name} is extended."]);

        return back();
    }

    /** A new end for the person's membership of the group. */
    public function extendMembership(Request $request, string $group, string $person, Members $members, Expiries $expiries): RedirectResponse
    {
        $group = Group::query()->find((int) $group) ?? abort(404);
        $until = $this->until($request, $expiries);

        if (! $members->setExpiry($group->name, self::login($person), $until, (string) $request->user()->getAuthIdentifier())) {
            throw ValidationException::withMessages(['until' => 'That membership has ended. Add them to the group again.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => self::name($person)."’s membership of {$group->display_name} is extended."]);

        return back();
    }

    /**
     * The request's person still assigned to its app on their own, live.
     *
     * @return Builder<ClientAssignment>
     */
    private function stillAssigned(CarbonInterface $now): Builder
    {
        $requests = (new AccessRequest)->getTable();

        return ClientAssignment::query()
            ->whereColumn('client_id', "{$requests}.client_id")
            ->whereColumn('user_id', "{$requests}.user_id")
            // Given by an approval: assigning someone directly clears it.
            ->whereNotNull('requested_by')
            ->tap(new Live($now));
    }

    /**
     * A later approval of the same person's request for the same app, which
     * took the request's place.
     *
     * @return Builder<AccessRequest>
     */
    private function approvedSince(): Builder
    {
        $requests = (new AccessRequest)->getTable();

        return AccessRequest::query()->from($requests, 'later')
            ->whereColumn('later.client_id', "{$requests}.client_id")
            ->whereColumn('later.user_id', "{$requests}.user_id")
            ->whereColumn('later.id', '>', "{$requests}.id")
            ->where('later.state', RequestState::Approved);
    }

    /**
     * @param  Collection<int, AccessRequest>  $requests
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $requests, string $adminId): array
    {
        $people = User::query()->whereKey([...$requests->pluck('user_id'), ...$requests->pluck('decided_by')->filter()])->get()->keyBy('id');
        $groups = GroupMember::query()->with('group')->whereIn('user_id', $requests->pluck('user_id'))->tap(new Live(Date::now()))->get()->groupBy('user_id');
        $levels = AcrLevels::of($this->assurance);
        $floor = config(Minimums::MINIMUM_ACR) ?? $levels->weakest();

        return array_values($requests->map(function (AccessRequest $request) use ($people, $groups, $levels, $floor, $adminId) {
            $person = $people->get($request->user_id);
            $waiting = $request->state === RequestState::Pending;
            $minimum = $request->client->min_acr;

            return [
                'id' => $request->id,
                'appId' => $request->client_id,
                'app' => $request->client->name,
                'person' => $person->name ?? $request->user_id,
                'email' => $person?->email,
                'groups' => array_values($groups->get($request->user_id, new Collection)->map(fn (GroupMember $membership) => $membership->group->display_name)->all()),
                'reason' => $request->reason,
                'at' => $request->created_at?->toIso8601String(),
                // A client's own minimum only ever raises the provider's.
                'level' => $minimum !== null && $levels->meets($minimum, $floor) ? $minimum : $floor,
                'factors' => $waiting && $person !== null ? self::factors($person) : [],
                'decidedBy' => $request->decided_by === null ? null : ($people->get($request->decided_by)->name ?? $request->decided_by),
                'decidedAt' => $request->decided_at?->toIso8601String(),
                'until' => $request->access_expires_at?->toIso8601String(),
                'canDecide' => $waiting && $this->authorizer->allows($adminId, Ability::DecideAccessRequests, RoleScope::client($request->client_id), $request->user_id),
            ];
        })->all());
    }

    /**
     * People's own assignments and their memberships that end in the next
     * ENDING_WITHIN_DAYS days, the SHOWN soonest, soonest first, each with who gave it and why,
     * and whether the admin may extend it.
     *
     * @return list<array<string, mixed>>
     */
    private function ending(string $adminId, CarbonInterface $now): array
    {
        $soon = fn (Builder $query) => $query->tap(new Live($now))->where('expires_at', '<=', UtcDateTime::of($now->copy()->addDays(self::ENDING_WITHIN_DAYS)))
            ->orderBy('expires_at')->limit(self::SHOWN);
        $assignments = ClientAssignment::query()->with('client')->whereNotNull('user_id')->tap($soon)
            ->whereHas('client', fn (Builder $query) => $query->where('revoked', false))->get();
        $memberships = GroupMember::query()->with('group')->tap($soon)->get();
        $people = User::query()->whereKey([...$assignments->pluck('user_id'), ...$assignments->pluck('approved_by')->filter(), ...$memberships->pluck('user_id')])->get()->keyBy('id');
        $reasons = AccessRequest::query()->where('state', RequestState::Approved)->whereIn('user_id', $assignments->pluck('user_id'))->orderBy('id')->get()
            ->keyBy(fn (AccessRequest $request) => "{$request->client_id} {$request->user_id}");
        $appsOf = ClientAssignment::query()->with('client')->whereIn('group_id', $memberships->pluck('group_id'))->tap(new Live($now))->get()->groupBy('group_id');
        $person = fn (string $id) => ['personId' => $id, 'person' => $people->get($id)->name ?? $id, 'email' => $people->get($id)?->email];

        $rows = [
            ...$assignments->map(fn (ClientAssignment $assignment) => [
                ...$person((string) $assignment->user_id),
                'app' => $assignment->client->name,
                'appId' => $assignment->client_id,
                'group' => null,
                'groupId' => null,
                'givenBy' => $assignment->approved_by === null ? null : ($people->get($assignment->approved_by)->name ?? $assignment->approved_by),
                'why' => $assignment->requested_by === null ? null : $reasons->get("{$assignment->client_id} {$assignment->user_id}")?->reason,
                'until' => $assignment->expires_at?->toIso8601String(),
                'canExtend' => $this->authorizer->allows($adminId, Ability::ManageAppAccess, RoleScope::client($assignment->client_id), $assignment->user_id),
            ]),
            ...$memberships->map(fn (GroupMember $membership) => [
                ...$person($membership->user_id),
                'app' => $appsOf->get($membership->group_id, new Collection)->pluck('client.name')->join(', ') ?: null,
                'appId' => null,
                'group' => $membership->group->display_name,
                'groupId' => $membership->group_id,
                'givenBy' => null,
                'why' => null,
                'until' => $membership->expires_at?->toIso8601String(),
                'canExtend' => $this->authorizer->allows($adminId, Ability::ManageMembers, RoleScope::group($membership->group_id), $membership->user_id),
            ]),
        ];

        usort($rows, fn (array $a, array $b) => $a['until'] <=> $b['until']);

        return array_slice($rows, 0, self::SHOWN);
    }

    /**
     * The request the route names, at the app it names, which the admin may
     * decide on the person who asked (the route's own check held the app).
     */
    private function decidable(Request $request, string $client, string $id): AccessRequest
    {
        $asked = ConsoleAuthorizer::isId($id) ? AccessRequest::query()->with('client')->find((int) $id) : null;

        if ($asked === null || $asked->client_id !== $client) {
            abort(404);
        }

        $this->authorizer->authorize((string) $request->user()->getAuthIdentifier(), Ability::DecideAccessRequests, RoleScope::client($client), $asked->user_id);

        return $asked;
    }

    /** The end the form asks for, or null for none. */
    private function until(Request $request, Expiries $expiries): ?CarbonInterface
    {
        $request->validate(['until' => ['nullable', 'string']]);

        return $expiries->parse($request->input('until'), 'until');
    }

    /** @return list<string> the kinds of sign-in method the person has beside a password and recovery codes ("totp", "passkey", …) */
    private static function factors(User $person): array
    {
        return array_values($person->keyring->all()
            ->reject(fn (Authenticator $authenticator) => $authenticator->isVirtual())
            ->pluck('factor')->diff(['password', 'recovery'])->unique()->all());
    }

    /** What the person signs in with, which the governance API names them by. */
    private static function login(string $id): string
    {
        return User::query()->find((int) $id)->email ?? abort(404);
    }

    private static function name(string $id): string
    {
        return User::query()->find((int) $id)->name ?? $id;
    }
}

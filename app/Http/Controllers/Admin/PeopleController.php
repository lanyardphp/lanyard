<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\SecurityController;
use App\Models\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ResponseFactory;
use Keyring\Events\SessionsRevoked;
use Keyring\Models\Authenticator;
use Keyring\Sessions\Sessions;
use Lanyard\Access\Live;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\Ability;
use Lanyard\Admin\AdminRoles;
use Lanyard\Contracts\HostSessions;
use Lanyard\Directory\Invitations;
use Lanyard\Events\PersonChanged;
use Lanyard\Lanyard;
use Lanyard\People\Offboarding;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The console's people: everyone with an account by name, found by a part
 * of their name or email address, each with their groups and sign-in
 * methods. A person's page has their groups, the apps they're assigned to
 * themselves, the apps they've signed in to, where they're signed in, their
 * sign-in methods and Keyring's log. Every active role reads it, about
 * anyone. An access admin ends one of their sessions, or every one (one
 * over a group, its members'), and one over everything offboards them with
 * a reason, or lets someone offboarded sign in again. "Invite person" makes
 * an invitation link as the invite command does, shown once; the audit log
 * records the invitation, not the address.
 *
 * @internal
 */
final class PeopleController extends Controller
{
    /** How many people the list shows, by name. */
    private const int SHOWN = 100;

    public function __construct(private readonly ConsoleAuthorizer $authorizer) {}

    public function index(Request $request): Response
    {
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';
        // The first SHOWN by name, and a search: pages once a directory outgrows that.
        $people = User::query()
            ->with(['authenticators' => fn ($query) => $query->confirmed()])
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('email', "%{$search}%")))
            ->orderBy('name')->orderBy('id')
            ->limit(self::SHOWN + 1)
            ->get();
        $shown = $people->take(self::SHOWN);
        $groups = GroupMember::query()->with('group')->whereIn('user_id', array_map('strval', $shown->modelKeys()))
            ->tap(new Live(Date::now()))->get()->groupBy('user_id');

        return Inertia::render('admin/people', [
            'search' => $search,
            'people' => array_values($shown->map(fn (User $person) => [
                'id' => (string) $person->id,
                'name' => $person->name,
                'email' => $person->email,
                'groups' => array_values($groups->get((string) $person->id, new Collection)->map(fn (GroupMember $membership) => $membership->group->display_name)->sort()->values()->all()),
                'factors' => self::factors($person->authenticators),
            ])->all()),
            'more' => $people->count() > self::SHOWN,
            'canInvite' => $this->authorizer->allows((string) $request->user()->getAuthIdentifier(), Ability::InvitePeople),
        ]);
    }

    public function show(Request $request, string $person, Sessions $sessions): Response
    {
        $user = self::person($person);
        $id = (string) $user->id;
        $now = Date::now();
        [$grants, $clients] = [Lanyard::table('grants'), Lanyard::table('clients')];

        return Inertia::render('admin/people/show', [
            'person' => [
                'id' => $id,
                'name' => $user->name,
                'email' => $user->email,
                'verified' => $user->email_verified_at !== null,
                'joinedAt' => $user->created_at?->toIso8601String(),
                'disabledAt' => $user->disabled_at?->toIso8601String(),
            ],
            'groups' => array_values(GroupMember::query()->with('group')->where('user_id', $id)->tap(new Live($now))->get()
                ->map(fn (GroupMember $membership) => ['name' => $membership->group->display_name, 'until' => $membership->expires_at?->toIso8601String()])
                ->sortBy('name')->values()->all()),
            'assignments' => array_values(ClientAssignment::query()->with('client')->where('user_id', $id)->tap(new Live($now))
                ->whereHas('client', fn (Builder $query) => $query->where('revoked', false))->get()
                ->map(fn (ClientAssignment $assignment) => ['app' => $assignment->client->name, 'appId' => $assignment->client_id, 'until' => $assignment->expires_at?->toIso8601String()])
                ->sortBy('app')->values()->all()),
            // The apps they've signed in to, as their own launcher lists them.
            'grants' => DB::table("{$grants} as grants")
                ->join("{$clients} as clients", 'clients.id', '=', 'grants.client_id')
                ->where('grants.user_id', $id)
                ->where('clients.revoked', false)
                ->orderByDesc('grants.updated_at')
                ->get(['grants.client_id', 'clients.name', 'grants.created_at', 'grants.updated_at'])
                ->map(fn (object $grant) => [
                    'app' => $grant->name,
                    'appId' => $grant->client_id,
                    'firstSignedInAt' => Date::parse($grant->created_at)->toIso8601String(),
                    'lastSignedInAt' => Date::parse($grant->updated_at)->toIso8601String(),
                ]),
            'sessions' => $sessions->list($request, $user),
            'factors' => array_values($user->keyring->all()
                ->reject(fn (Authenticator $authenticator) => $authenticator->isVirtual())
                ->map(fn (Authenticator $authenticator) => [
                    'factor' => $authenticator->factor,
                    'name' => $authenticator->name,
                    'createdAt' => $authenticator->created_at?->toIso8601String(),
                    'lastUsedAt' => $authenticator->last_used_at?->toIso8601String(),
                ])->all()),
            'log' => SecurityController::activity($user),
            'canEndSessions' => $this->authorizer->onPerson((string) $request->user()->getAuthIdentifier(), Ability::EndSessions, $id),
            'canOffboard' => $this->authorizer->onPerson((string) $request->user()->getAuthIdentifier(), Ability::OffboardPeople, $id),
        ]);
    }

    /**
     * One of their sessions ends, wherever "remember me" has carried it
     * since, as when they end it themselves: Keyring announces it, which
     * ends its IdP session and tells each app it signed them in to.
     */
    public function endSession(Request $request, string $person, string $session, Sessions $sessions, Dispatcher $events): RedirectResponse
    {
        $user = self::person($person);
        $sessions->revoke($user, $sessions->find($user, $session) ?? abort(404));

        $events->dispatch(new SessionsRevoked($user, 1));
        $events->dispatch(new PersonChanged(PersonChanged::SESSIONS_ENDED, (string) $user->id, (string) $request->user()->getAuthIdentifier(), ['sessions' => 'one']));
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is signed out of that browser."]);

        return to_route('admin.people.show', $user->id);
    }

    /** Every session of theirs ends, and their "remember me" and trusted devices with them (HostSessions::signOutEverywhere()). */
    public function endSessions(Request $request, string $person, HostSessions $sessions, Dispatcher $events): RedirectResponse
    {
        $user = self::person($person);
        $sessions->signOutEverywhere((string) $user->id);

        $events->dispatch(new PersonChanged(PersonChanged::SESSIONS_ENDED, (string) $user->id, (string) $request->user()->getAuthIdentifier(), ['sessions' => 'all']));
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is signed out everywhere."]);

        return to_route('admin.people.show', $user->id);
    }

    /**
     * They can't sign in from now on (users.disabled_at, which Keyring asks),
     * then Lanyard offboards them: signed out everywhere, and every token,
     * group, app, consent, admin role and waiting request of theirs taken,
     * each in the audit log by the admin, the reason on its own row. Asked
     * again, it finishes what a failure left.
     */
    public function offboard(Request $request, string $person, Offboarding $offboarding): RedirectResponse
    {
        $user = self::person($person);
        $given = $request->validate(['reason' => ['required', 'string', 'max:'.AdminRoles::REASON_MAX_LENGTH]])['reason'];
        $reason = AdminRoles::reason(is_string($given) ? $given : '');

        $user->forceFill(['disabled_at' => $user->disabled_at ?? Date::now()])->save();
        $offboarding->offboard((string) $user->id, (string) $request->user()->getAuthIdentifier(), $reason);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is offboarded and can’t sign in."]);

        return to_route('admin.people.show', $user->id);
    }

    /** Someone offboarded may sign in again, with nothing offboarding took given back. */
    public function enable(Request $request, string $person, Dispatcher $events): RedirectResponse
    {
        $user = self::person($person);
        // One statement, so of two at once only one lets them back and writes the row.
        $enabled = User::query()->whereKey($user->id)->whereNotNull('disabled_at')->update(['disabled_at' => null]) === 1;
        abort_unless($enabled, 404);

        $events->dispatch(new PersonChanged(PersonChanged::ENABLED, (string) $user->id, (string) $request->user()->getAuthIdentifier()));
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} can sign in again."]);

        return to_route('admin.people.show', $user->id);
    }

    /**
     * A link that lets the address make an account, as the invite command
     * prints, shown in this response alone: the browser is told to keep
     * none of it. The audit log records an ID of the link, never the address.
     */
    public function invite(Request $request, Invitations $invitations, Dispatcher $events, ResponseFactory $inertia): HttpResponse
    {
        $email = (string) $request->validate(
            ['email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')]],
            ['email.unique' => ':input already has an account.'],
        )['email'];
        $link = $invitations->link($email, route('dashboard'));

        $events->dispatch(new PersonChanged(PersonChanged::INVITED, null, (string) $request->user()->getAuthIdentifier(), [
            'invitation' => substr(hash('sha256', $link), 0, 16),
        ]));

        $page = new Response('admin/people/invited', $inertia->getShared(), [
            'email' => $email,
            'link' => $link,
            'days' => Invitations::DAYS,
        ], 'app', $inertia->getVersion(), encryptHistory: true, urlResolver: fn () => route('admin.people', absolute: false));

        $response = $page->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public static function person(string $id): User
    {
        return (ctype_digit($id) ? User::query()->find((int) $id) : null) ?? abort(404);
    }

    /**
     * @param  Collection<int, Authenticator>  $authenticators
     * @return list<string> the kinds of sign-in method beside a password and recovery codes ("totp", "passkey", …)
     */
    private static function factors(Collection $authenticators): array
    {
        return array_values($authenticators->pluck('factor')->diff(['password', 'recovery'])->unique()->sort()->values()->all());
    }
}

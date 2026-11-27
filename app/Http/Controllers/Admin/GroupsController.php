<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Access\Expiries;
use Lanyard\Access\Groups;
use Lanyard\Access\Live;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\Ability;
use Lanyard\Admin\RoleScope;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Contracts\Assurance;
use Lanyard\Contracts\People;

/**
 * The console's groups: each with how many are in it, the apps it's
 * assigned to and its minimum level; a group's page lists its members,
 * with when each membership ends, and its apps. Every active role reads
 * them. An access admin over everything, or an owner, creates, renames and
 * deletes groups, through Groups; an access admin over the group adds and
 * removes its members, through Members, and sets its minimum level, which
 * "Apply now" holds its members to at once. Each records the change in the
 * audit log with the admin as actor.
 *
 * @internal
 */
final class GroupsController extends Controller
{
    public function __construct(private readonly ConsoleAuthorizer $authorizer, private readonly Groups $groups, private readonly Assurance $assurance) {}

    public function index(Request $request): Response
    {
        $now = Date::now();
        $members = GroupMember::query()->tap(new Live($now))
            ->selectRaw('group_id, count(*) as members')->groupBy('group_id')->pluck('members', 'group_id');
        $apps = $this->assignments($now)->whereNotNull('group_id')->get()->groupBy('group_id');

        return Inertia::render('admin/groups', [
            'groups' => array_values($this->groups->all()->sortBy('display_name', SORT_STRING | SORT_FLAG_CASE)->map(fn (Group $group) => [
                'id' => $group->id,
                'name' => $group->name,
                'displayName' => $group->display_name,
                'members' => (int) ($members[$group->id] ?? 0),
                'apps' => $apps->get($group->id)?->map(fn (ClientAssignment $assignment) => $assignment->client->name)->sort()->values()->all() ?? [],
                'minAcr' => $group->min_acr,
            ])->all()),
            'canManage' => $this->authorizer->allows((string) $request->user()->getAuthIdentifier(), Ability::ManageGroups),
        ]);
    }

    public function show(Request $request, string $group): Response
    {
        $group = self::group($group);
        $adminId = (string) $request->user()->getAuthIdentifier();
        $now = Date::now();
        $memberships = GroupMember::query()->where('group_id', $group->id)->tap(new Live($now))->get();
        $people = User::query()->whereKey($memberships->pluck('user_id')->all())->get()->keyBy('id');
        $canManageMembers = $this->authorizer->allows($adminId, Ability::ManageMembers, RoleScope::group($group->id));

        return Inertia::render('admin/groups/show', [
            'group' => ['id' => $group->id, 'name' => $group->name, 'displayName' => $group->display_name, 'minAcr' => $group->min_acr],
            'members' => array_values($memberships->map(fn (GroupMember $membership) => [
                'id' => $membership->user_id,
                'name' => $people->get($membership->user_id)->name ?? $membership->user_id,
                'email' => $people->get($membership->user_id)?->email,
                'until' => $membership->expires_at?->toIso8601String(),
                // One allows() per member: fine for hundreds; one read of everyone's admin roles if groups grow to thousands.
                'canRemove' => $canManageMembers && $this->authorizer->allows($adminId, Ability::ManageMembers, RoleScope::group($group->id), $membership->user_id),
            ])->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values()->all()),
            'apps' => array_values($this->assignments($now)->where('group_id', $group->id)->get()
                ->map(fn (ClientAssignment $assignment) => ['app' => $assignment->client->name, 'appId' => $assignment->client_id, 'until' => $assignment->expires_at?->toIso8601String()])
                ->sortBy('app')->values()->all()),
            'canManage' => $this->authorizer->allows($adminId, Ability::ManageGroups),
            'canManageMembers' => $canManageMembers,
            'canChangeMinimum' => $this->authorizer->allows($adminId, Ability::ChangeGroupMinimum, RoleScope::group($group->id)),
            'levels' => AcrLevels::of($this->assurance)->all(),
        ]);
    }

    /** A new group; its name is what the groups claim sends, so one already taken is refused, never renamed. */
    public function store(Request $request): RedirectResponse
    {
        $given = $request->validate(
            ['display_name' => ['required', 'string'], 'name' => ['required', 'string', Rule::unique(Group::class, 'name')]],
            ['name.unique' => 'There is already a group named ":input".'],
        );

        $group = $this->groups->create($given['name'], $given['display_name'], (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$group->display_name} is created."]);

        return to_route('admin.groups.show', $group->id);
    }

    /** A new display name; the name the groups claim sends stays. */
    public function rename(Request $request, string $group): RedirectResponse
    {
        $group = self::group($group);
        $request->validate(['display_name' => ['required', 'string']]);

        $this->groups->rename($group->name, (string) $request->input('display_name'), (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return to_route('admin.groups.show', $group->id);
    }

    /** The group goes, and with it its memberships and the apps it gave its members (Groups::delete()). */
    public function destroy(Request $request, string $group): RedirectResponse
    {
        $group = self::group($group);

        $this->groups->delete($group->name, (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$group->display_name} is deleted."]);

        return to_route('admin.groups');
    }

    /**
     * The least level its members sign in to every app at, one the provider
     * declares, or none of its own; with "Apply now" they're signed out of
     * every app they're signed in to (Groups::applySettings()).
     */
    public function setMinimum(Request $request, string $group): RedirectResponse
    {
        $group = self::group($group);
        $given = $request->validate(['min_acr' => ['nullable', 'string'], 'apply_now' => ['boolean']]);

        ['signed_out' => $signedOut] = $this->groups->applySettings($group->name, ['min_acr' => $given['min_acr'] ?? null], $request->boolean('apply_now'), (string) $request->user()->getAuthIdentifier());

        $apps = count($signedOut);
        Inertia::flash('toast', ['type' => 'success', 'message' => $request->boolean('apply_now')
            ? 'Saved, and its members are signed out of '.($apps === 1 ? '1 app' : "{$apps} apps").'.'
            : 'Saved.']);

        return to_route('admin.groups.show', $group->id);
    }

    /**
     * Someone joins the group, until the end of a day the admin chose (a
     * moment) or for good; they're named by the address they sign in with,
     * and the admin may not add themselves, nor, unless an owner, an admin.
     */
    public function addMember(Request $request, string $group, Members $members, People $people, Expiries $expiries): RedirectResponse
    {
        $group = self::group($group);
        $adminId = (string) $request->user()->getAuthIdentifier();
        $given = $request->validate(['email' => ['required', 'string'], 'until' => ['nullable', 'string']]);
        $person = $people->findByLogin($given['email'])
            ?? throw ValidationException::withMessages(['email' => "Nobody signs in as {$given['email']}."]);
        $this->authorizer->authorizeOnPerson($adminId, Ability::ManageMembers, RoleScope::group($group->id), (string) $person->getAuthIdentifier(), 'email');

        $members->add($group->name, $given['email'], $expiries->parse($given['until'] ?? null, 'until'), $adminId);

        $name = $person instanceof User ? $person->name : $given['email'];
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$name} is in {$group->display_name}."]);

        return to_route('admin.groups.show', $group->id);
    }

    /** They leave the group, and are signed out of each app it gave them that they can't use another way (Members::remove()). */
    public function removeMember(Request $request, string $group, string $person, Members $members): RedirectResponse
    {
        $group = self::group($group);
        $member = User::query()->find((int) $person) ?? abort(404);

        if (! $members->remove($group->name, $member->email, (string) $request->user()->getAuthIdentifier())) {
            abort(404);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$member->name} is no longer in {$group->display_name}."]);

        return to_route('admin.groups.show', $group->id);
    }

    /** @return Builder<ClientAssignment> live assignments to apps that aren't retired, with the app */
    private function assignments(DateTimeInterface $now): Builder
    {
        return ClientAssignment::query()->with('client')->tap(new Live($now))
            ->whereHas('client', fn (Builder $query) => $query->where('revoked', false));
    }

    private static function group(string $id): Group
    {
        return (ctype_digit($id) ? Group::query()->find((int) $id) : null) ?? abort(404);
    }
}

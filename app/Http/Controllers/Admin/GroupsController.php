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
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Access\Groups;
use Lanyard\Access\Live;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\Ability;

/**
 * The console's groups: each with how many are in it, the apps it's
 * assigned to and its minimum level; a group's page lists its members,
 * with when each membership ends, and its apps. Every active role reads
 * them. An access admin over everything, or an owner, creates, renames and
 * deletes groups, through Groups, which records each change in the audit
 * log with the admin as actor.
 *
 * @internal
 */
final class GroupsController extends Controller
{
    public function __construct(private readonly ConsoleAuthorizer $authorizer, private readonly Groups $groups) {}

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
        $now = Date::now();
        $memberships = GroupMember::query()->where('group_id', $group->id)->tap(new Live($now))->get();
        $people = User::query()->whereKey($memberships->pluck('user_id')->all())->get()->keyBy('id');

        return Inertia::render('admin/groups/show', [
            'group' => ['id' => $group->id, 'name' => $group->name, 'displayName' => $group->display_name, 'minAcr' => $group->min_acr],
            'members' => array_values($memberships->map(fn (GroupMember $membership) => [
                'id' => $membership->user_id,
                'name' => $people->get($membership->user_id)->name ?? $membership->user_id,
                'email' => $people->get($membership->user_id)?->email,
                'until' => $membership->expires_at?->toIso8601String(),
            ])->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values()->all()),
            'apps' => array_values($this->assignments($now)->where('group_id', $group->id)->get()
                ->map(fn (ClientAssignment $assignment) => ['app' => $assignment->client->name, 'appId' => $assignment->client_id, 'until' => $assignment->expires_at?->toIso8601String()])
                ->sortBy('app')->values()->all()),
            'canManage' => $this->authorizer->allows((string) $request->user()->getAuthIdentifier(), Ability::ManageGroups),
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

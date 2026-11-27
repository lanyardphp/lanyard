<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Lanyard\Access\Assignments;
use Lanyard\Access\Expiries;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\Ability;
use Lanyard\Admin\RoleScope;
use Lanyard\Contracts\People;
use Lanyard\Models\Client;

/**
 * Who an app admits, changed on its page: a group or a person given access,
 * until the end of a day the admin chose (a moment) or for good, and taken
 * off it again, each through Assignments as the admin, which the audit log
 * records. The console's middleware wants an access admin over the app (a
 * group's assignment is the app's access, not the group's); a person given
 * in the form is checked here, as the route can't name them.
 *
 * @internal
 */
final class AssignmentsController extends Controller
{
    public function __construct(private readonly Assignments $assignments, private readonly Expiries $expiries) {}

    public function storePerson(Request $request, string $client, People $people, ConsoleAuthorizer $authorizer): RedirectResponse
    {
        $app = self::app($client);
        $adminId = (string) $request->user()->getAuthIdentifier();
        $given = $request->validate(['email' => ['required', 'string'], 'until' => ['nullable', 'string']]);
        $person = $people->findByLogin($given['email'])
            ?? throw ValidationException::withMessages(['email' => "Nobody signs in as {$given['email']}."]);
        $authorizer->authorizeOnPerson($adminId, Ability::ManageAppAccess, RoleScope::client($app->id), (string) $person->getAuthIdentifier(), 'email');

        $this->assignments->assignPerson($app, $given['email'], $this->expiries->parse($given['until'] ?? null, 'until'), $adminId);

        return $this->done($app, ($person instanceof User ? $person->name : $given['email'])." may use {$app->name}.");
    }

    /** They're signed out of the app, unless they may use it another way (Assignments::unassignPerson()). */
    public function destroyPerson(Request $request, string $client, string $person): RedirectResponse
    {
        $app = self::app($client);
        $assigned = User::query()->find((int) $person) ?? abort(404);

        if (! $this->assignments->unassignPerson($app, $assigned->email, (string) $request->user()->getAuthIdentifier())) {
            abort(404);
        }

        return $this->done($app, "{$assigned->name} may no longer use {$app->name}.");
    }

    public function storeGroup(Request $request, string $client): RedirectResponse
    {
        $app = self::app($client);
        $given = $request->validate(['group' => ['required', 'integer'], 'until' => ['nullable', 'string']]);
        $group = Group::query()->find((int) $given['group']) ?? throw ValidationException::withMessages(['group' => 'Choose one of the groups.']);

        $this->assignments->assignGroup($app, $group->name, $this->expiries->parse($given['until'] ?? null, 'until'), (string) $request->user()->getAuthIdentifier());

        return $this->done($app, "{$group->display_name} may use {$app->name}.");
    }

    /** Its members are signed out of the app, each unless they may use it another way (Assignments::unassignGroup()). */
    public function destroyGroup(Request $request, string $client, string $group): RedirectResponse
    {
        $app = self::app($client);
        $group = (ctype_digit($group) ? Group::query()->find((int) $group) : null) ?? abort(404);

        if (! $this->assignments->unassignGroup($app, $group->name, (string) $request->user()->getAuthIdentifier())) {
            abort(404);
        }

        return $this->done($app, "{$group->display_name} may no longer use {$app->name}.");
    }

    private function done(Client $app, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('admin.apps.show', ['client' => $app->id, 'tab' => 'access']);
    }

    /** The app with exactly this ID, unless it's retired: a retired app admits nobody, whoever is assigned. */
    private static function app(string $id): Client
    {
        $app = Client::query()->whereKey($id)->first();

        if ($app === null || $app->id !== $id || $app->revoked) {
            abort(404);
        }

        return $app;
    }
}

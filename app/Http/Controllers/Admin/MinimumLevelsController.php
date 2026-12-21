<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Config\Repository;
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Access\Groups;
use Lanyard\Access\Models\Group;
use Lanyard\Assurance\Minimums;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;

/**
 * The console's minimum levels: the provider's, which the environment sets
 * and the console only shows, and each app's and group's, each changed on
 * its own page (an app's sign-in tab, a group's page) with "Apply now".
 *
 * @internal
 */
final class MinimumLevelsController extends Controller
{
    /** The variable the provider's minimum comes from (config/lanyard.php). */
    private const string VARIABLE = 'LANYARD_MINIMUM_ACR';

    public function index(Repository $config, Clients $clients, Groups $groups): Response
    {
        return Inertia::render('admin/minimum-levels', [
            'provider' => ['acr' => $config->get(Minimums::MINIMUM_ACR), 'variable' => self::VARIABLE],
            'apps' => array_values($clients->all()->reject(fn (Client $client) => $client->revoked)
                ->map(fn (Client $client) => ['id' => $client->id, 'name' => $client->name, 'minAcr' => $client->min_acr])->all()),
            'groups' => array_values($groups->all()->sortBy('display_name', SORT_STRING | SORT_FLAG_CASE)
                ->map(fn (Group $group) => ['id' => $group->id, 'displayName' => $group->display_name, 'minAcr' => $group->min_acr])->all()),
        ]);
    }
}

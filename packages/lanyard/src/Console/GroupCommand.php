<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Groups;
use Lanyard\Access\RaisedMinimums;

#[Signature('lanyard:group
    {action : create, update, delete or list}
    {name? : The group\'s name: 1 to 64 lowercase letters, digits, "-" and "_"; it never changes, since the groups claim sends it}
    {--display-name= : What people see, which update changes (default: the name)}
    {--min-acr= : The least level its members sign in to every app at, one of the levels this provider declares, or "none"; create and update set it, and left out it stays as it is}
    {--apply-now : With --min-acr: sign its members out of every app now, keeping their IdP sessions, so each meets the level at once, not at their next sign in}')]
#[Description('Create (or update), rename, set the minimum level of, delete or list the groups that clients can be assigned to')]
final class GroupCommand extends Command
{
    use AppliesMinimumNow;
    use PrintsStoredText;
    use ReportsRefusals;
    use WarnsWithoutBackChannel;

    public function handle(Groups $groups, RaisedMinimums $minimums, DatabaseManager $db): int
    {
        $action = $this->argument('action');

        try {
            return match ($action) {
                'create' => $this->create($groups, $minimums, $db),
                'update' => $this->update($groups, $minimums, $db),
                'delete' => $this->delete($groups),
                'list' => $this->showAll($groups),
                default => throw ValidationException::withMessages(['action' => "The action is create, update, delete or list, not \"{$action}\" (action)."]),
            };
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, ['display_name' => '--display-name', 'min_acr' => '--min-acr']);
        }
    }

    /**
     * Made, or kept and renamed when given another display name, so a setup
     * script can run again. In one transaction, so a refused --min-acr makes
     * nothing. --apply-now signs the members out once the new minimum has
     * committed: RaisedMinimums locks each client in turn, and a code issued
     * below the minimum meanwhile redeems nothing (Redemptions). Holding
     * every client locked until the minimum commits would stop every sign
     * in and refresh at once. A run stopped part way has set the minimum;
     * run it again with --apply-now to sign out the rest.
     */
    private function create(Groups $groups, RaisedMinimums $minimums, DatabaseManager $db): int
    {
        $appliesNow = $this->appliesNow();
        $group = $db->transaction(function () use ($groups) {
            $group = $groups->create($this->groupName(), $this->option('display-name'), null);
            $this->setMinimumAcr($groups, $group->name);

            return $group;
        });
        $signedOut = $appliesNow ? $minimums->applyToMembersOf($group) : [];

        $this->components->info("Group \"{$group->name}\" (".self::printable($group->display_name).') is ready.');
        $this->reportMinimumAcr($group->name, $signedOut);

        return self::SUCCESS;
    }

    /** In one transaction, so a refused --min-acr renames nothing; --apply-now once it commits, as create() does. */
    private function update(Groups $groups, RaisedMinimums $minimums, DatabaseManager $db): int
    {
        $appliesNow = $this->appliesNow();
        $displayName = $this->option('display-name');

        if ($displayName === null && $this->option('min-acr') === null) {
            throw ValidationException::withMessages(['--display-name' => 'Give the new display name (--display-name): a group\'s name never changes.']);
        }

        $group = $db->transaction(function () use ($groups, $displayName) {
            $group = $groups->named($this->groupName(), 'name');

            if ($displayName !== null) {
                $group = $groups->rename($group->name, $displayName, null);
            }

            $this->setMinimumAcr($groups, $group->name);

            return $group;
        });
        $signedOut = $appliesNow ? $minimums->applyToMembersOf($group) : [];

        if ($displayName !== null) {
            $this->components->info("Group \"{$group->name}\" is now called \"".self::printable($group->display_name).'".');
        }

        $this->reportMinimumAcr($group->name, $signedOut);

        return self::SUCCESS;
    }

    /** --min-acr, when given: the least level the group's members sign in to every app at, or none. */
    private function setMinimumAcr(Groups $groups, string $name): void
    {
        $given = $this->option('min-acr');

        if ($given !== null) {
            $groups->setMinimumAcr($name, $given === 'none' ? null : $given, null);
        }
    }

    /**
     * What a given --min-acr set, once it's set, and whom --apply-now signed out.
     *
     * @param  array<string, int>  $signedOut
     */
    private function reportMinimumAcr(string $name, array $signedOut): void
    {
        $given = $this->option('min-acr');

        if ($given === null) {
            return;
        }

        $this->line($given === 'none'
            ? "Group \"{$name}\" has no minimum level."
            : "Members of \"{$name}\" sign in to every app at {$given} or above, from their next sign in.");

        if ($this->option('apply-now')) {
            $this->reportSignedOut($signedOut);
        }
    }

    private function delete(Groups $groups): int
    {
        $name = $this->groupName();
        $clients = $groups->clientsOf($groups->named($name, 'name'));
        $groups->delete($name, null);

        $this->components->info("Group \"{$name}\" is deleted, and its memberships and its assignments to clients with it.");
        $clients->each($this->warnIfOnlyTokensCanBeRevoked(...));

        return self::SUCCESS;
    }

    private function showAll(Groups $groups): int
    {
        $all = $groups->all();

        if ($all->isEmpty()) {
            $this->components->info('There are no groups yet.');

            return self::SUCCESS;
        }

        $this->table(['Name', 'Display name'], $all->map(fn ($group) => [$group->name, self::printable($group->display_name)]));

        return self::SUCCESS;
    }

    /** @throws ValidationException when it's left out */
    private function groupName(): string
    {
        return $this->argument('name') ?? throw ValidationException::withMessages(['name' => 'Name the group (name).']);
    }
}

<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Groups;

#[Signature('lanyard:group
    {action : create, update, delete or list}
    {name? : The group\'s name: 1 to 64 lowercase letters, digits, "-" and "_"; it never changes, since the groups claim sends it}
    {--display-name= : What people see, which update changes (default: the name)}
    {--min-acr= : The least level its members sign in to every app at, one of the levels this provider declares, or "none"; create and update set it, and left out it stays as it is}
    {--apply-now : With --min-acr: sign its members out of every app now, keeping their IdP sessions, so each meets the level at once, not at their next sign in}')]
/** @internal */
#[Description('Create (or update), rename, set the minimum level of, delete or list the groups that clients can be assigned to')]
final class GroupCommand extends Command
{
    use AppliesMinimumNow;
    use PrintsStoredText;
    use ReportsRefusals;
    use WarnsWithoutBackChannel;

    public function handle(Groups $groups): int
    {
        $action = $this->argument('action');

        try {
            return match ($action) {
                'create' => $this->create($groups),
                'update' => $this->update($groups),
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
     * script can run again, with --min-acr in the same transaction, so a
     * refused level makes nothing; --apply-now once it commits
     * (Groups::applySettings()).
     */
    private function create(Groups $groups): int
    {
        $appliesNow = $this->appliesNow();
        ['group' => $group, 'signed_out' => $signedOut] = $groups->applySettings($this->groupName(), $this->givenSettings(), $appliesNow, create: true);

        $this->components->info("Group \"{$group->name}\" (".self::printable($group->display_name).') is ready.');
        $this->reportMinimumAcr($group->name, $signedOut);

        return self::SUCCESS;
    }

    /** Renamed and given --min-acr in one transaction, so a refused level renames nothing; --apply-now once it commits, as create() does. */
    private function update(Groups $groups): int
    {
        $appliesNow = $this->appliesNow();
        $displayName = $this->option('display-name');

        if ($displayName === null && $this->option('min-acr') === null) {
            throw ValidationException::withMessages(['--display-name' => 'Give the new display name (--display-name): a group\'s name never changes.']);
        }

        ['group' => $group, 'signed_out' => $signedOut] = $groups->applySettings($this->groupName(), $this->givenSettings(), $appliesNow);

        if ($displayName !== null) {
            $this->components->info("Group \"{$group->name}\" is now called \"".self::printable($group->display_name).'".');
        }

        $this->reportMinimumAcr($group->name, $signedOut);

        return self::SUCCESS;
    }

    /** @return array{display_name?: string|null, min_acr?: string|null} --display-name and --min-acr ("none" for none), when given */
    private function givenSettings(): array
    {
        $settings = ['display_name' => $this->option('display-name')];
        $given = $this->option('min-acr');

        if ($given !== null) {
            $settings['min_acr'] = $given === 'none' ? null : $given;
        }

        return $settings;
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

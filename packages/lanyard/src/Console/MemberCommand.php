<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Expiries;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;

#[Signature('lanyard:member
    {action : add, remove or list}
    {group : The group\'s name}
    {person? : Who, by what they sign in with}
    {--expires= : When the membership ends: a moment ("2026-12-01T09:00:00Z") or a time from now ("+30 days"); left out, it lasts}')]
/** @internal */
#[Description('Add (or update), remove or list the people in a group')]
final class MemberCommand extends Command
{
    use PrintsStoredText;
    use ReportsRefusals;
    use WarnsWithoutBackChannel;

    public function handle(Members $members, Groups $groups, Expiries $expiries): int
    {
        $action = $this->argument('action');

        try {
            return match ($action) {
                'add' => $this->add($members, $expiries),
                'remove' => $this->remove($members, $groups),
                'list' => $this->showAll($members),
                default => throw ValidationException::withMessages(['action' => "The action is add, remove or list, not \"{$action}\" (action)."]),
            };
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, ['expires' => '--expires']);
        }
    }

    /** Added, or given the new expiry when they're in it already, so a setup script can run again. */
    private function add(Members $members, Expiries $expiries): int
    {
        $group = $this->argument('group');
        $person = $this->person();
        $expiresAt = $expiries->parse($this->option('expires'));

        $members->add($group, $person, $expiresAt, null);

        $this->components->info($expiresAt === null
            ? "\"{$person}\" is in \"{$group}\", with no expiry."
            : "\"{$person}\" is in \"{$group}\" until {$expiresAt->toIso8601ZuluString()}."
        );

        return self::SUCCESS;
    }

    private function remove(Members $members, Groups $groups): int
    {
        $group = $this->argument('group');
        $person = $this->person();

        if (! $members->remove($group, $person, null)) {
            $this->components->info("\"{$person}\" wasn't in \"{$group}\".");

            return self::SUCCESS;
        }

        $this->components->info("\"{$person}\" is out of \"{$group}\".");
        $groups->clientsOf($groups->named($group))->each($this->warnIfOnlyTokensCanBeRevoked(...));

        return self::SUCCESS;
    }

    private function showAll(Members $members): int
    {
        $group = $this->argument('group');
        $all = $members->of($group);

        if ($all->isEmpty()) {
            $this->components->info("Nobody is in \"{$group}\".");

            return self::SUCCESS;
        }

        $this->table(['User ID', 'Expires'], $all->map(fn ($member) => [self::printable($member->user_id), $member->expires_at?->toIso8601ZuluString()]));

        return self::SUCCESS;
    }

    /** @throws ValidationException when it's left out */
    private function person(): string
    {
        return $this->argument('person') ?? throw ValidationException::withMessages(['person' => 'Name the person, by what they sign in with (person).']);
    }
}

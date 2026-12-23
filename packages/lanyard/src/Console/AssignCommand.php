<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Expiries;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;

#[Signature('lanyard:assign
    {action : add, remove or list}
    {client-id : The client\'s ID, as lanyard:client printed it}
    {--group= : A group, by its name (give this or --person)}
    {--person= : A person, by what they sign in with (give this or --group)}
    {--expires= : When the assignment ends: a moment ("2026-12-01T09:00:00Z") or a time from now ("+30 days"); left out, it lasts}')]
/** @internal */
#[Description('Add (or update), remove or list the groups and people who may use a client, one at a time (lanyard:client-settings --access replaces its groups at once)')]
final class AssignCommand extends Command
{
    use PrintsStoredText;
    use ReportsRefusals;
    use WarnsWithoutBackChannel;

    public function handle(Clients $clients, Assignments $assignments, Expiries $expiries): int
    {
        $action = $this->argument('action');
        $id = $this->argument('client-id');

        try {
            $client = $clients->find($id) ?? throw ValidationException::withMessages(['client-id' => "There is no client \"{$id}\" (client-id)."]);

            return match ($action) {
                'add' => $this->add($assignments, $expiries, $client),
                'remove' => $this->remove($assignments, $client),
                'list' => $this->showAll($assignments, $client),
                default => throw ValidationException::withMessages(['action' => "The action is add, remove or list, not \"{$action}\" (action)."]),
            };
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, ['group' => '--group', 'person' => '--person', 'expires' => '--expires']);
        }
    }

    /** Assigned, or given the new expiry when assigned already, so a setup script can run again. */
    private function add(Assignments $assignments, Expiries $expiries, Client $client): int
    {
        [$kind, $name] = $this->assignee();
        $expiresAt = $expiries->parse($this->option('expires'));
        $app = self::printable($client->name);

        if ($kind === 'group') {
            $assignments->assignGroup($client, $name, $expiresAt, null);
            $who = "Group \"{$name}\"";
        } else {
            $assignments->assignPerson($client, $name, $expiresAt, null);
            $who = "\"{$name}\"";
        }

        $this->components->info($expiresAt === null
            ? "{$who} may use \"{$app}\", with no expiry."
            : "{$who} may use \"{$app}\" until {$expiresAt->toIso8601ZuluString()}."
        );

        return self::SUCCESS;
    }

    private function remove(Assignments $assignments, Client $client): int
    {
        [$kind, $name] = $this->assignee();
        $app = self::printable($client->name);

        if ($kind === 'group') {
            $removed = $assignments->unassignGroup($client, $name, null);
            $who = "Group \"{$name}\"";
        } else {
            $removed = $assignments->unassignPerson($client, $name, null);
            $who = "\"{$name}\"";
        }

        if (! $removed) {
            $this->components->info("{$who} wasn't assigned to \"{$app}\".");

            return self::SUCCESS;
        }

        $this->components->info("{$who} is no longer assigned to \"{$app}\".");
        $this->warnIfOnlyTokensCanBeRevoked($client);

        return self::SUCCESS;
    }

    private function showAll(Assignments $assignments, Client $client): int
    {
        $app = self::printable($client->name);

        if ($client->access === ClientAccess::Everyone) {
            $this->components->warn("Everyone may use \"{$app}\" (lanyard:client-settings --access): those assigned matter once it admits only them.");
        }

        $all = $assignments->of($client);

        if ($all->isEmpty()) {
            $this->components->info("Nobody is assigned to \"{$app}\".");

            return self::SUCCESS;
        }

        $this->table(['Assigned', 'Expires'], $all->map(fn ($assignment) => [
            $assignment->group === null ? 'person '.self::printable($assignment->user_id) : "group {$assignment->group->name}",
            $assignment->expires_at?->toIso8601ZuluString(),
        ]));

        return self::SUCCESS;
    }

    /**
     * @return array{'group'|'person', string} the group or the person given, never both
     *
     * @throws ValidationException
     */
    private function assignee(): array
    {
        $group = $this->option('group');
        $person = $this->option('person');

        if (($group === null) === ($person === null)) {
            throw ValidationException::withMessages(['--group' => 'Give one group (--group) or one person (--person).']);
        }

        return $group !== null ? ['group', $group] : ['person', $person];
    }
}

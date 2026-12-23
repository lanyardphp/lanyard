<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Logins;
use Lanyard\Admin\AdminRoles;

#[Signature('lanyard:break-glass
    {person : Who, by what they sign in with: someone already eligible to be an owner (lanyard:admin grant)}
    {--reason= : Why, at most 500 characters: kept in the audit log and the alert}')]
/** @internal */
#[Description('Make someone an owner for one hour, without the console\'s fresh verification, when no other owner can activate: it is written to the audit log and alerted in the log, and every admin page says so while it lasts')]
final class BreakGlassCommand extends Command
{
    use ReportsRefusals;

    public function handle(AdminRoles $roles, Logins $logins): int
    {
        $login = (string) $this->argument('person');

        try {
            $activation = $roles->breakGlass($logins->userIdOf($login), (string) $this->option('reason'));
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, ['reason' => '--reason']);
        }

        $this->components->warn("\"{$login}\" is an owner until {$activation->activeUntil?->format('Y-m-d\TH:i:s\Z')}.");
        $this->line('  The console still asks them to sign in with a second factor and to verify again before it lets them in.');

        return self::SUCCESS;
    }
}

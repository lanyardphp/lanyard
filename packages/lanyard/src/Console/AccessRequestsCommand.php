<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Logins;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('lanyard:access-requests
    {action : list, approve or deny}
    {id? : The request\'s ID, as list prints it (approve, deny)}
    {--by= : Who decides, by what they sign in with; never who asked (approve, deny)}
    {--expires= : When the access an approval gives ends: a moment ("2026-12-01T09:00:00Z") or a time from now ("+30 days"); left out, it lasts (approve)}
    {--reason= : Why it is denied, on one line of at most 500 characters (deny)}')]
#[Description('List the access requests waiting for a decision, or approve or deny one')]
final class AccessRequestsCommand extends Command
{
    use ReportsRefusals;

    /** The API's word for each option, for ReportsRefusals. */
    private const array OPTIONS = ['approver' => '--by', 'expires' => '--expires', 'reason' => '--reason'];

    public function handle(AccessRequests $requests, Logins $logins): int
    {
        $action = $this->argument('action');

        try {
            return match ($action) {
                'list' => $this->showPending($requests),
                'approve' => $this->approve($requests, $logins),
                'deny' => $this->deny($requests, $logins),
                default => throw ValidationException::withMessages(['action' => "The action is list, approve or deny, not \"{$action}\" (action)."]),
            };
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, self::OPTIONS);
        }
    }

    private function showPending(AccessRequests $requests): int
    {
        $pending = $requests->listPending();

        if ($pending->isEmpty()) {
            $this->components->info('No access request is waiting for a decision.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'User ID', 'App', 'Asked at', 'Reason'], $pending->map(fn ($request) => [
            $request->id,
            self::printable($request->user_id),
            self::printable($request->client->name),
            $request->created_at?->toIso8601ZuluString(),
            self::printable($request->reason ?? ''),
        ]));

        return self::SUCCESS;
    }

    private function approve(AccessRequests $requests, Logins $logins): int
    {
        $request = $requests->approve($this->id(), $this->approverId($logins), $this->option('expires'));
        $expiresAt = $request->access_expires_at?->toIso8601ZuluString();

        $this->components->info($expiresAt === null
            ? "Request {$request->id} is approved: {$request->user_id} may use \"{$request->client->name}\", with no expiry."
            : "Request {$request->id} is approved: {$request->user_id} may use \"{$request->client->name}\" until {$expiresAt}."
        );

        return self::SUCCESS;
    }

    private function deny(AccessRequests $requests, Logins $logins): int
    {
        $request = $requests->deny($this->id(), $this->approverId($logins), $this->option('reason'));

        $this->components->info("Request {$request->id} is denied: {$request->user_id} may not use \"{$request->client->name}\", and may ask again.");

        return self::SUCCESS;
    }

    /** @throws ValidationException when it's left out or isn't one */
    private function id(): int
    {
        $id = $this->argument('id');

        if ($id === null || ! ctype_digit($id)) {
            throw ValidationException::withMessages(['id' => 'Name the request by its ID, as list prints it (id).']);
        }

        return (int) $id;
    }

    /**
     * --by's ID; left out, null, which the API refuses by name.
     *
     * @throws ValidationException when nobody signs in with it
     */
    private function approverId(Logins $logins): ?string
    {
        $by = $this->option('by');

        return $by === null ? null : $logins->userIdOf($by, 'approver');
    }

    /**
     * What a person typed, printed as it reads in an operator's terminal:
     * console markup ("<fg=red>") escaped, and each control or formatting
     * character (an escape sequence, a line break, a right-to-left override)
     * shown as its code point. The API refuses control characters in a
     * reason, but a row written some other way is printed safely too.
     */
    private static function printable(string $text): string
    {
        $visible = preg_replace_callback('/[\p{Cc}\p{Cf}]/u', fn (array $character) => sprintf('\u{%04X}', mb_ord($character[0])), mb_scrub($text, 'UTF-8'));

        return OutputFormatter::escape((string) $visible);
    }
}

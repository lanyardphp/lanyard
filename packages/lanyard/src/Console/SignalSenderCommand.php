<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Lanyard\Models\SignalSender;
use Lanyard\Signals\Effects;
use Lanyard\Signals\Senders;

#[Signature('lanyard:signal-sender
    {action : add, update, remove or list}
    {issuer? : The iss the sender\'s SETs carry}
    {--jwks-uri= : The https URL its public keys are published at (a JWKS)}
    {--jwks= : Its public keys inline: a JWKS, in JSON}
    {--event=* : An event type it may send, by its URI; repeat for each, or "none". Given, it replaces the list}
    {--client= : The client an app sender is bound to: it names people by their sub at that client, and is refused once the client is revoked; "none" for a security vendor}
    {--email-subjects : A security vendor\'s sender may name people by email address}
    {--no-email-subjects : It may not}')]
/** @internal */
#[Description('Add (or update), update, remove or list who may send this IdP security events (SETs), and what each event type does')]
final class SignalSenderCommand extends Command
{
    use PrintsStoredText;
    use ReportsRefusals;

    public function handle(Senders $senders, Effects $effects): int
    {
        $action = $this->argument('action');

        try {
            return match ($action) {
                'add' => $this->save($senders, $effects),
                'update' => $this->save($senders, $effects, $senders->named($this->issuer())),
                'remove' => $this->remove($senders),
                'list' => $this->showAll($senders),
                default => throw ValidationException::withMessages(['action' => "The action is add, update, remove or list, not \"{$action}\" (action)."]),
            };
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, [
                'jwks_uri' => '--jwks-uri',
                'jwks' => '--jwks',
                'event_types' => '--event',
                'client_id' => '--client',
                'email_subjects' => '--email-subjects',
            ]);
        }
    }

    /** Added, or changed when it's there, so a setup script can run again; update only changes one that's there. */
    private function save(Senders $senders, Effects $effects, ?SignalSender $existing = null): int
    {
        $settings = $this->settings();

        if ($existing !== null && $settings === []) {
            throw ValidationException::withMessages(['action' => 'Give what changes: --jwks-uri, --jwks, --event, --client or --email-subjects.']);
        }

        $sender = $senders->save($this->issuer(), $settings);

        $this->components->info("Signal sender \"{$sender->issuer}\" is ready.");
        $this->line('Keys: '.self::keys($sender));
        $this->line('Names people by: '.self::namesPeopleBy($sender));
        $this->describeEvents($sender, $effects);

        return self::SUCCESS;
    }

    /** @return array{jwks_uri?: string, jwks?: string, event_types?: list<string>, client_id?: string|null, email_subjects?: bool} */
    private function settings(): array
    {
        /** @var list<string> $events */
        $events = $this->option('event');
        $client = $this->option('client');
        $settings = array_filter([
            'jwks_uri' => $this->option('jwks-uri'),
            'jwks' => $this->option('jwks'),
            'event_types' => $events === [] ? null : array_values(array_diff($events, ['none'])),
        ], fn (mixed $value) => $value !== null);

        if (is_string($client)) {
            $settings['client_id'] = $client === 'none' ? null : $client;
        }

        if ($this->option('email-subjects') && $this->option('no-email-subjects')) {
            throw ValidationException::withMessages(['email_subjects' => 'Give --email-subjects or --no-email-subjects, not both.']);
        }

        if ($this->option('email-subjects') || $this->option('no-email-subjects')) {
            $settings['email_subjects'] = (bool) $this->option('email-subjects');
        }

        return $settings;
    }

    /** Each type it may send, with what it does; a warning where an app's ordinary sign outs would sign people out everywhere. */
    private function describeEvents(SignalSender $sender, Effects $effects): void
    {
        if ($sender->event_types === []) {
            $this->line('May send no event types yet (--event).');

            return;
        }

        $this->line('May send:');

        foreach ($sender->event_types as $type) {
            $this->line("  {$type}: {$effects->describe($type)}");
        }

        if ($sender->client !== null && in_array(Effects::SESSION_REVOKED, $sender->event_types, true)) {
            $this->components->warn('Many apps send session-revoked whenever someone signs out of them: each sign out at "'.self::printable($sender->client->name).'" then signs that person out everywhere.');
        }
    }

    private function remove(Senders $senders): int
    {
        $issuer = $this->issuer();
        $senders->remove($issuer);

        $this->components->info("Signal sender \"{$issuer}\" is removed: its SETs are refused from now on.");

        return self::SUCCESS;
    }

    private function showAll(Senders $senders): int
    {
        $all = $senders->all();

        if ($all->isEmpty()) {
            $this->components->info('There are no signal senders yet: every SET is refused.');

            return self::SUCCESS;
        }

        $this->table(['Issuer', 'Keys', 'Names people by', 'Event types'], $all->map(fn (SignalSender $sender) => [
            $sender->issuer,
            self::keys($sender),
            self::namesPeopleBy($sender),
            $sender->event_types === [] ? 'none' : implode("\n", $sender->event_types),
        ]));

        return self::SUCCESS;
    }

    private static function keys(SignalSender $sender): string
    {
        return $sender->jwks_uri ?? 'inline';
    }

    private static function namesPeopleBy(SignalSender $sender): string
    {
        return match (true) {
            $sender->client !== null => 'their sub at "'.self::printable($sender->client->name).'" (iss_sub)',
            $sender->email_subjects => 'their email address',
            default => 'nobody (a vendor names people by email only with --email-subjects)',
        };
    }

    /** @throws ValidationException when it's left out */
    private function issuer(): string
    {
        return $this->argument('issuer') ?? throw ValidationException::withMessages(['issuer' => 'Name the sender by its issuer (issuer).']);
    }
}

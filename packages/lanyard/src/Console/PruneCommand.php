<?php

namespace Lanyard\Console;

use DateInterval;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Lanyard\Audit\AuditLog;
use Lanyard\Clients\Clients;
use Lanyard\OAuth\AuthCodes;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Signals\ReceivedSignals;
use Psr\Clock\ClockInterface;

/** @internal */
#[Signature('lanyard:prune {--hours=168 : How long an ended IdP session is kept, with its failed logout deliveries, and a security event}')]
#[Description('Delete the IdP sessions and security events of a while ago once every logout token is delivered or failed, the OpenID Connect context of expired codes, and replaced client secrets that stopped working, the jtis of received signals past their age, and audit log rows older than lanyard.audit.keep_for days (scheduled hourly)')]
final class PruneCommand extends Command
{
    public function handle(IdpSessions $sessions, SecurityEvents $events, Clients $clients, AuthCodes $codes, ClockInterface $clock, ReceivedSignals $signals, AuditLog $audit): int
    {
        $before = $clock->now()->sub(new DateInterval('PT'.(int) $this->option('hours').'H'));

        $sessionCount = $sessions->prune($before);
        $eventCount = $events->prune($before);
        $codeCount = $codes->forgetExpiredContexts();
        $secretCount = $clients->forgetExpiredPreviousSecrets();

        $this->components->info("Deleted {$sessionCount} ended IdP sessions, {$eventCount} security events, the context of {$codeCount} expired codes, and {$secretCount} replaced client secrets.");

        $signalCount = $signals->prune();
        $this->components->info("Deleted the jtis of {$signalCount} received signals past their age.");

        $auditCount = $audit->prune();
        $this->components->info("Deleted {$auditCount} audit log rows older than it keeps them.");

        return self::SUCCESS;
    }
}

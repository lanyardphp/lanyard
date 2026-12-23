<?php

namespace Lanyard\Laravel\Listeners;

use Illuminate\Auth\Events\PasswordReset;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\SecurityEvents\SecurityEvents;

/**
 * Laravel's PasswordReset, which the host fires once a reset link set a new
 * password (Breeze's and Fortify's resets do): a password update, as CAEP
 * credential-change to apps with a stream. A password changed any other
 * way is the host's to report (SecurityEvents::credentialChanged()), unless
 * Fortify's update did it. Only for the guard's people
 * (LaravelSessions::isGuards()): a reset on another broker's table is
 * someone else's, whatever their ID.
 *
 * @internal
 */
final readonly class ReportPasswordResets
{
    public function __construct(private SecurityEvents $events, private LaravelSessions $sessions) {}

    public function handle(PasswordReset $event): void
    {
        if ($this->sessions->isGuards($event->user, credentialChanged: true)) {
            $this->events->credentialChanged((string) $event->user->getAuthIdentifier(), 'password', 'update');
        }
    }
}

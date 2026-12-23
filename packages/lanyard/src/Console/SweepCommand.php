<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Admin\AdminRoles;
use Lanyard\Health\Readiness;
use Lanyard\SecurityEvents\LogoutDeliveries;
use Lanyard\SecurityEvents\SsfDeliveries;
use Lanyard\Sessions\IdpSessions;

/** @internal */
#[Signature('lanyard:sweep')]
#[Description('Send again the logout tokens and SETs the queue lost, cancel the SETs older than receivers accept, end the IdP sessions whose host session idled out, expired or is gone, sign people out of the clients their expired memberships and assignments gave them, end the admin role activations whose time is up, and leave the heartbeat the readiness check reads (scheduled every minute)')]
final class SweepCommand extends Command
{
    public function handle(IdpSessions $sessions, LogoutDeliveries $deliveries, ExpiredAccess $expiredAccess, SsfDeliveries $ssf, AdminRoles $adminRoles, Readiness $readiness): int
    {
        $deliveries->resendOverdue();
        $ssf->sweep();
        $sessions->sweep();
        $expiredAccess->end();
        $adminRoles->endExpired();
        $readiness->heartbeat();

        return self::SUCCESS;
    }
}

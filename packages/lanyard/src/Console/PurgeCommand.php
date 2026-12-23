<?php

namespace Lanyard\Console;

use DateInterval;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\RefreshToken;
use Lanyard\Support\UtcDateTime;
use Psr\Clock\ClockInterface;

#[Signature('lanyard:purge
    {--expired : Delete codes and tokens that expired a while ago (the only kind it deletes)}
    {--hours=168 : How long after expiring they are kept}')]
/** @internal */
#[Description('Delete the codes and tokens that expired a while ago (scheduled hourly)')]
final class PurgeCommand extends Command
{
    public function handle(ClockInterface $clock): int
    {
        // A revoked code or token that hasn't expired is still read: a code
        // to catch a second redemption and to revoke what it gave, a token
        // to answer that it's revoked.
        if (! $this->option('expired')) {
            $this->components->error('Only expired codes and tokens are purged: run it with --expired.');

            return self::FAILURE;
        }

        $before = $clock->now()->sub(new DateInterval('PT'.(int) $this->option('hours').'H'));

        $counts = collect([AuthCode::class, AccessToken::class, RefreshToken::class])
            ->map(fn (string $model) => $model::query()->where('expires_at', '<', UtcDateTime::of($before))->delete());

        $this->components->info("Deleted {$counts->sum()} codes and tokens that expired before {$before->format(DATE_ATOM)}.");

        return self::SUCCESS;
    }
}

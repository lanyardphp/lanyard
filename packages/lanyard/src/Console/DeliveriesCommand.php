<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Lanyard\SecurityEvents\LogoutDeliveries;
use Lanyard\SecurityEvents\SsfDeliveries;
use stdClass;

#[Signature('lanyard:deliveries
    {id?* : Only these deliveries (the IDs this command lists)}
    {--client= : Only this client\'s deliveries}
    {--retry : Send them again, with every attempt ahead of them}')]
/** @internal */
#[Description('List the back-channel logout tokens and SSF SETs clients never took (refused, or every attempt failed), and with --retry send them again')]
final class DeliveriesCommand extends Command
{
    use PrintsStoredText;

    /** How much of an error prints, so a long one can't wrap text into place as another row. */
    private const int ERROR_WIDTH = 200;

    public function handle(LogoutDeliveries $deliveries, SsfDeliveries $ssf): int
    {
        /** @var list<string> $ids */
        $ids = $this->argument('id');
        $numeric = array_values(array_filter($ids, ctype_digit(...)));
        $failed = $deliveries->failed($numeric, $this->option('client'))->concat($ssf->failed($numeric, $this->option('client')))->sortBy('id')->values();
        $unknown = array_diff($ids, $failed->pluck('id')->map(fn (mixed $id) => (string) $id)->all());

        if ($unknown !== []) {
            $this->components->error('No failed delivery has the ID '.implode(', ', $unknown).'. Run lanyard:deliveries to list the failed ones.');

            return self::FAILURE;
        }

        if ($failed->isEmpty()) {
            $this->components->info('No back-channel logout delivery has failed.');
            $this->components->info('No SSF delivery has failed.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'Client', 'Event', 'Channel', 'Attempts', 'Failed at (UTC)', 'Error'], $failed->map(fn (stdClass $delivery) => [
            $delivery->id,
            self::printable("{$delivery->client_name} ({$delivery->client_id})"),
            $delivery->event_type,
            $delivery->channel,
            $delivery->attempts,
            $delivery->failed_at,
            self::printable($delivery->last_error, self::ERROR_WIDTH),
        ]));

        if (! $this->option('retry')) {
            return self::SUCCESS;
        }

        [$logoutIds, $setIds] = $failed->partition(fn (stdClass $delivery) => $delivery->channel === LogoutDeliveries::CHANNEL)
            ->map(fn (Collection $channel) => $channel->pluck('id')->map(fn (mixed $id) => (int) $id));

        if ($logoutIds->isNotEmpty()) {
            $this->components->info("Sending {$deliveries->retry($logoutIds)} logout tokens again.");
        }

        if ($setIds->isNotEmpty()) {
            $retried = $ssf->retry($setIds);
            $this->components->info("Sending {$retried} SETs again.");

            if ($retried < $setIds->count()) {
                $this->components->warn(($setIds->count() - $retried).' SETs are older than the 24 hours receivers accept them for, and stay failed.');
            }
        }

        return self::SUCCESS;
    }
}

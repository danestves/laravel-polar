<?php

namespace Danestves\LaravelPolar\Commands;

use Danestves\LaravelPolar\Data;
use Danestves\LaravelPolar\LaravelPolar;
use Danestves\LaravelPolar\Support\PolarRecords;
use Illuminate\Console\Command;

/**
 * Backfill local orders and subscriptions from the Polar API.
 *
 * Useful when installing the package against an existing Polar account, or after a webhook
 * outage: the same sync methods the webhook handlers use are applied to every remote row.
 */
class SyncCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'polar:sync
                            {--resource=all : What to sync: all, orders, or subscriptions}
                            {--limit=100 : Records per page (capped at 100)}
                            {--dry-run : Report what would be synced without writing to the database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill local Polar orders and subscriptions from the Polar API';

    public function handle(): int
    {
        $resource = (string) $this->option('resource');
        $limit = min(100, max(1, (int) $this->option('limit')));
        $dryRun = (bool) $this->option('dry-run');

        if (! \in_array($resource, ['all', 'orders', 'subscriptions'], true)) {
            $this->error("Invalid resource [{$resource}]. Use one of: all, orders, subscriptions.");

            return static::FAILURE;
        }

        if (! is_string(config('polar.access_token')) || config('polar.access_token') === '') {
            $this->error('Polar access token not set. Add POLAR_ACCESS_TOKEN to your environment first.');

            return static::FAILURE;
        }

        try {
            if ($resource === 'all' || $resource === 'orders') {
                $this->syncOrders($limit, $dryRun);
            }

            if ($resource === 'all' || $resource === 'subscriptions') {
                $this->syncSubscriptions($limit, $dryRun);
            }
        } catch (\Throwable $exception) {
            $this->error("Failed to sync from Polar: {$exception->getMessage()}");

            return static::FAILURE;
        }

        return static::SUCCESS;
    }

    private function syncOrders(int $limit, bool $dryRun): void
    {
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        $page = 1;

        do {
            $response = LaravelPolar::client()->page('/v1/orders/', Data\Order::class, [
                'limit' => $limit,
                'page' => $page,
            ]);

            if (\count($response) === 0) {
                break;
            }

            foreach ($response as $order) {
                $billable = PolarRecords::billableFor($order->customer->metadata);

                if ($billable === null) {
                    $this->warn("Skipping order {$order->id}: could not resolve a local billable from the customer metadata.");
                    $counts['skipped']++;

                    continue;
                }

                $created = $dryRun
                    ? LaravelPolar::$orderModel::query()->where('polar_id', $order->id)->doesntExist()
                    : PolarRecords::syncOrder($order, $billable)->wasRecentlyCreated;

                $counts[$created ? 'created' : 'updated']++;
            }

            $page++;
        } while ($page <= $response->pagination->maxPage);

        $this->report('orders', $counts, $dryRun);
    }

    private function syncSubscriptions(int $limit, bool $dryRun): void
    {
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        $page = 1;

        do {
            $response = LaravelPolar::client()->page('/v1/subscriptions/', Data\Subscription::class, [
                'limit' => $limit,
                'page' => $page,
            ]);

            if (\count($response) === 0) {
                break;
            }

            foreach ($response as $subscription) {
                $billable = PolarRecords::billableFor($subscription->customer->metadata);

                if ($billable === null) {
                    $this->warn("Skipping subscription {$subscription->id}: could not resolve a local billable from the customer metadata.");
                    $counts['skipped']++;

                    continue;
                }

                $created = $dryRun
                    ? LaravelPolar::$subscriptionModel::query()->where('polar_id', $subscription->id)->doesntExist()
                    : PolarRecords::syncSubscription($subscription, $billable)->wasRecentlyCreated;

                $counts[$created ? 'created' : 'updated']++;
            }

            $page++;
        } while ($page <= $response->pagination->maxPage);

        $this->report('subscriptions', $counts, $dryRun);
    }

    /**
     * @param  array{created: int, updated: int, skipped: int}  $counts
     */
    private function report(string $resource, array $counts, bool $dryRun): void
    {
        $prefix = $dryRun ? 'Dry run: ' : '';

        $this->info(sprintf(
            '%s%s — %d created, %d updated, %d skipped.',
            $prefix,
            $resource,
            $counts['created'],
            $counts['updated'],
            $counts['skipped'],
        ));
    }
}

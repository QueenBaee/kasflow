<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\RadiusOutboxService;
use App\Services\RadiusSyncService;
use Illuminate\Console\Command;

class ReconcileRadiusCommand extends Command
{
    protected $signature = 'kasflow:radius-reconcile
        {--store= : Specific store ID to reconcile}
        {--repair : Repair mismatched RADIUS rows to match Kasflow}
        {--dispatch-pending : Also dispatch pending outbox items}';

    protected $description = 'Compare Kasflow billing state with FreeRADIUS tables and optionally repair discrepancies';

    public function handle(RadiusSyncService $syncService, RadiusOutboxService $outboxService): int
    {
        if ($this->option('dispatch-pending')) {
            $dispatched = $outboxService->dispatchPending();
            $this->info("Dispatched {$dispatched} pending outbox item(s).");
        }

        $repair = (bool) $this->option('repair');
        $storeId = $this->option('store');

        $stores = $storeId
            ? Store::where('id', (int) $storeId)->get()
            : Store::all();

        $totalDiscrepancies = 0;
        $totalRepaired = 0;

        foreach ($stores as $store) {
            $result = $syncService->reconcileStore($store, $repair);
            $count = count($result['discrepancies']);
            $totalDiscrepancies += $count;
            $totalRepaired += $result['repaired'];

            $this->line("Store #{$store->id} ({$store->name}): checked {$result['checked_customers']} customers, {$result['checked_packages']} packages, {$count} discrepancies, {$result['repaired']} repaired.");
        }

        if (! $storeId) {
            $orphans = $syncService->findOrphanUsernames($repair);
            $this->line('Orphan RADIUS usernames: '.count($orphans));
        }

        $this->info("Reconciliation complete. Total discrepancies: {$totalDiscrepancies}, repaired: {$totalRepaired}.");

        return self::SUCCESS;
    }
}

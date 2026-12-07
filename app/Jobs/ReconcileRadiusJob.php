<?php

namespace App\Jobs;

use App\Models\Store;
use App\Services\RadiusSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Periodic reconciliation job verifying FreeRADIUS tables match Kasflow source of truth.
 */
class ReconcileRadiusJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?int $storeId = null,
        public readonly bool $repair = true
    ) {
    }

    public function handle(RadiusSyncService $syncService): void
    {
        $stores = $this->storeId
            ? Store::where('id', $this->storeId)->get()
            : Store::all();

        foreach ($stores as $store) {
            $syncService->reconcileStore($store, $this->repair);
        }

        if ($this->storeId === null) {
            $syncService->findOrphanUsernames($this->repair);
        }
    }
}

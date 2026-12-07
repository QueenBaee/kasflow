<?php

namespace App\Services;

use App\Enums\OutboxStatus;
use App\Enums\SyncStatus;
use App\Jobs\SyncOutboxItemJob;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\RadiusSyncOutbox;
use Illuminate\Support\Facades\DB;

/**
 * Transactional outbox dispatcher for FreeRADIUS synchronization jobs.
 */
class RadiusOutboxService
{
    public function enqueueCustomerSync(Customer $customer, array $payload = []): RadiusSyncOutbox
    {
        $customer->forceFill(['sync_status' => SyncStatus::Pending])->save();

        return $this->enqueue(
            storeId: $customer->store_id,
            customerId: $customer->id,
            packageId: null,
            operation: 'sync_customer',
            payload: $payload
        );
    }

    public function enqueuePackageSync(InternetPackage $package, array $payload = []): RadiusSyncOutbox
    {
        return $this->enqueue(
            storeId: $package->store_id,
            customerId: null,
            packageId: $package->id,
            operation: 'sync_package',
            payload: $payload
        );
    }

    public function enqueueCustomerPurge(Customer $customer, array $payload = []): RadiusSyncOutbox
    {
        return $this->enqueue(
            storeId: $customer->store_id,
            customerId: $customer->id,
            packageId: null,
            operation: 'purge_customer',
            payload: $payload
        );
    }

    /**
     * Re-dispatch pending outbox entries (e.g., after worker restart or transient failure).
     */
    public function dispatchPending(int $limit = 100): int
    {
        $items = RadiusSyncOutbox::where('status', OutboxStatus::Pending)
            ->where(function ($query) {
                $query->whereNull('available_at')
                    ->orWhere('available_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($items as $item) {
            SyncOutboxItemJob::dispatch($item->id)->onQueue(config('radius.queue', 'default'));
        }

        return $items->count();
    }

    private function enqueue(
        int $storeId,
        ?int $customerId,
        ?int $packageId,
        string $operation,
        array $payload = []
    ): RadiusSyncOutbox {
        $outbox = RadiusSyncOutbox::create([
            'store_id' => $storeId,
            'customer_id' => $customerId,
            'internet_package_id' => $packageId,
            'operation' => $operation,
            'payload' => $payload,
            'status' => OutboxStatus::Pending,
            'available_at' => now(),
        ]);

        DB::afterCommit(function () use ($outbox) {
            SyncOutboxItemJob::dispatch($outbox->id)->onQueue(config('radius.queue', 'default'));
        });

        return $outbox;
    }
}

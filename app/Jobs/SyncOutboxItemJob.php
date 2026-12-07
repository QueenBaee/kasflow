<?php

namespace App\Jobs;

use App\Enums\OutboxStatus;
use App\Enums\SyncStatus;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\RadiusSyncOutbox;
use App\Services\RadiusSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Processes a single transactional outbox item via RadiusSyncService.
 */
class SyncOutboxItemJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 300];

    public function __construct(public readonly int $outboxId)
    {
    }

    public function handle(RadiusSyncService $syncService): void
    {
        $outbox = RadiusSyncOutbox::find($this->outboxId);
        if (! $outbox || $outbox->status === OutboxStatus::Completed) {
            return;
        }

        $outbox->forceFill([
            'status' => OutboxStatus::Processing,
            'attempts' => $outbox->attempts + 1,
        ])->save();

        try {
            $this->executeOperation($syncService, $outbox);

            $outbox->forceFill([
                'status' => OutboxStatus::Completed,
                'processed_at' => now(),
                'last_error' => null,
            ])->save();
        } catch (Throwable $e) {
            $isExhausted = $this->attempts() >= $this->tries;

            $outbox->forceFill([
                'status' => $isExhausted ? OutboxStatus::Failed : OutboxStatus::Pending,
                'last_error' => $e->getMessage(),
            ])->save();

            $customer = $outbox->customer_id
                ? Customer::withTrashed()->find($outbox->customer_id)
                : null;

            $syncService->recordFailure(
                storeId: $outbox->store_id,
                customer: $customer,
                outbox: $outbox,
                operation: $outbox->operation,
                errorMessage: $e->getMessage()
            );

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        $outbox = RadiusSyncOutbox::find($this->outboxId);
        if (! $outbox) {
            return;
        }

        $outbox->forceFill([
            'status' => OutboxStatus::Failed,
            'last_error' => $exception->getMessage(),
        ])->save();

        if ($outbox->customer_id) {
            $customer = Customer::withTrashed()->find($outbox->customer_id);
            if ($customer) {
                $customer->forceFill([
                    'sync_status' => SyncStatus::Failed,
                    'sync_error' => $exception->getMessage(),
                ])->save();
            }
        }
    }

    private function executeOperation(RadiusSyncService $syncService, RadiusSyncOutbox $outbox): void
    {
        match ($outbox->operation) {
            'sync_customer' => $syncService->syncCustomer(
                $this->resolveCustomer($outbox),
                $outbox
            ),
            'sync_package' => $syncService->syncPackage(
                $this->resolvePackage($outbox),
                $outbox
            ),
            'purge_customer' => $syncService->purgeCustomer(
                $this->resolveCustomer($outbox),
                $outbox
            ),
            default => throw new RuntimeException("Unsupported outbox operation: {$outbox->operation}"),
        };
    }

    private function resolveCustomer(RadiusSyncOutbox $outbox): Customer
    {
        $customer = $outbox->customer_id
            ? Customer::withTrashed()->find($outbox->customer_id)
            : null;

        if (! $customer) {
            throw new RuntimeException("Customer {$outbox->customer_id} not found for outbox {$outbox->id}.");
        }

        return $customer;
    }

    private function resolvePackage(RadiusSyncOutbox $outbox): InternetPackage
    {
        $package = $outbox->internet_package_id
            ? InternetPackage::withTrashed()->find($outbox->internet_package_id)
            : null;

        if (! $package) {
            throw new RuntimeException("Package {$outbox->internet_package_id} not found for outbox {$outbox->id}.");
        }

        return $package;
    }
}

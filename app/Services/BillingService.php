<?php

namespace App\Services;

use App\Enums\CustomerStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\DisconnectCustomerSessionJob;
use App\Models\BillingAuditLog;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\Invoice;
use App\Models\RadiusCredential;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Orchestrates Kasflow billing lifecycle flows and delegates RADIUS sync via transactional outbox.
 */
class BillingService
{
    public function __construct(
        private readonly RadiusOutboxService $outboxService,
        private readonly ?RadiusSettingsService $settingsService = null
    ) {
    }

    /**
     * Flow 1: Register a new customer in inactive state (Auth-Type := Reject) with initial unpaid invoice.
     *
     * @return array{customer: Customer, subscription: Subscription, invoice: Invoice, credential: RadiusCredential}
     */
    public function registerCustomer(
        Store $store,
        array $customerData,
        InternetPackage $package,
        string $servicePassword,
        ?User $actor = null,
        ?Carbon $dueDate = null
    ): array {
        if ($package->store_id !== $store->id) {
            throw new InvalidArgumentException('Internet package does not belong to the specified store.');
        }

        return DB::transaction(function () use ($store, $customerData, $package, $servicePassword, $actor, $dueDate) {
            $customer = Customer::create([
                'store_id' => $store->id,
                'name' => $customerData['name'],
                'phone' => $customerData['phone'] ?? null,
                'email' => $customerData['email'] ?? null,
                'address' => $customerData['address'] ?? null,
                'service_username' => $customerData['service_username'],
                'status' => CustomerStatus::Registered,
            ]);

            $credential = new RadiusCredential([
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'username' => $customer->service_username,
                'active_group' => $package->radius_group_name,
                'auth_type' => config('radius.auth_attribute', 'Cleartext-Password'),
                'is_rejected' => true,
                'reply_attributes' => $customerData['reply_attributes'] ?? null,
            ]);
            $credential->setPlainPassword($servicePassword);
            $credential->save();

            $subscription = Subscription::create([
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'internet_package_id' => $package->id,
                'status' => SubscriptionStatus::Pending,
                'grace_period_days' => $customerData['grace_period_days'] ?? null,
                'auto_renew' => $customerData['auto_renew'] ?? true,
            ]);

            $periodStart = now();
            $periodEnd = (clone $periodStart)->addDays($package->billing_period_days);

            $invoice = Invoice::create([
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'subscription_id' => $subscription->id,
                'internet_package_id' => $package->id,
                'invoice_number' => $this->generateInvoiceNumber($store->id),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'due_date' => ($dueDate ?? $periodStart)->toDateString(),
                'amount' => $package->price,
                'status' => InvoiceStatus::Unpaid,
            ]);

            $this->audit(
                storeId: $store->id,
                customerId: $customer->id,
                actor: $actor,
                action: 'customer.registered',
                auditable: $customer,
                before: null,
                after: [
                    'status' => CustomerStatus::Registered->value,
                    'package_id' => $package->id,
                    'invoice_number' => $invoice->invoice_number,
                ]
            );

            $this->outboxService->enqueueCustomerSync($customer, ['reason' => 'customer_registered']);

            return [
                'customer' => $customer->fresh(),
                'subscription' => $subscription->fresh(),
                'invoice' => $invoice->fresh(),
                'credential' => $credential->fresh(),
            ];
        });
    }

    /**
     * Flow 2: Mark an invoice paid, record Kasflow income transaction, activate/renew service, and sync RADIUS.
     */
    public function payInvoice(
        Invoice $invoice,
        ?User $actor = null,
        string $paymentMethod = 'cash',
        ?string $notes = null
    ): Invoice {
        if ($invoice->status === InvoiceStatus::Void) {
            throw new InvalidArgumentException("Cannot pay void invoice {$invoice->invoice_number}.");
        }

        if ($invoice->status === InvoiceStatus::Paid) {
            return $invoice;
        }

        return DB::transaction(function () use ($invoice, $actor, $paymentMethod, $notes) {
            $invoice->loadMissing(['customer.radiusCredential', 'subscription.internetPackage', 'store']);
            $customer = $invoice->customer;
            $subscription = $invoice->subscription;
            $package = $subscription->internetPackage;
            $credential = $customer->radiusCredential;

            $wasSuspended = $customer->status === CustomerStatus::Suspended;
            $beforeState = [
                'invoice_status' => $invoice->status->value,
                'customer_status' => $customer->status->value,
                'expiration_at' => $credential?->expiration_at?->toIso8601String(),
            ];

            $transactionUserId = $actor?->id ?? $invoice->store->owner_id;
            $transaction = Transaction::create([
                'store_id' => $invoice->store_id,
                'user_id' => $transactionUserId,
                'type' => 'income',
                'amount' => $invoice->totalAmount(),
                'category' => 'Internet Billing',
                'note' => $notes ?? "Pembayaran invoice {$invoice->invoice_number} ({$customer->name})",
                'transaction_date' => now()->toDateString(),
            ]);

            $invoice->update([
                'transaction_id' => $transaction->id,
                'status' => InvoiceStatus::Paid,
                'paid_at' => now(),
                'paid_by_user_id' => $actor?->id,
                'payment_method' => $paymentMethod,
                'notes' => $notes ?? $invoice->notes,
            ]);

            // Renewal extends from existing period_end when still in the future; otherwise starts now.
            $anchor = ($subscription->current_period_end && $subscription->current_period_end->isFuture())
                ? $subscription->current_period_end->copy()
                : now();
            $newPeriodEnd = $anchor->copy()->addDays($package->billing_period_days);

            $subscription->update([
                'status' => SubscriptionStatus::Active,
                'started_at' => $subscription->started_at ?? now(),
                'current_period_start' => $anchor,
                'current_period_end' => $newPeriodEnd,
                'next_billing_date' => $newPeriodEnd->toDateString(),
            ]);

            $customer->update([
                'status' => CustomerStatus::Active,
                'activated_at' => $customer->activated_at ?? now(),
                'suspended_at' => null,
            ]);

            if ($credential) {
                $credential->update([
                    'is_rejected' => false,
                    'active_group' => $package->radius_group_name,
                    'expiration_at' => $newPeriodEnd,
                ]);
            }

            $this->audit(
                storeId: $invoice->store_id,
                customerId: $customer->id,
                actor: $actor,
                action: 'invoice.paid',
                auditable: $invoice,
                before: $beforeState,
                after: [
                    'invoice_status' => InvoiceStatus::Paid->value,
                    'customer_status' => CustomerStatus::Active->value,
                    'expiration_at' => $newPeriodEnd->toIso8601String(),
                    'transaction_id' => $transaction->id,
                ]
            );

            $this->outboxService->enqueueCustomerSync($customer, ['reason' => 'invoice_paid']);

            if ($wasSuspended) {
                $this->dispatchCoaDisconnect($customer->id);
            }

            return $invoice->fresh();
        });
    }

    /**
     * Flow 3: Suspend a customer due to overdue payment and queue CoA disconnect.
     */
    public function suspendCustomer(
        Customer $customer,
        ?User $actor = null,
        string $reason = 'Overdue invoice'
    ): Customer {
        return DB::transaction(function () use ($customer, $actor, $reason) {
            $customer->loadMissing(['radiusCredential', 'activeSubscription']);
            $beforeState = [
                'status' => $customer->status->value,
                'is_rejected' => $customer->radiusCredential?->is_rejected,
            ];

            $customer->update([
                'status' => CustomerStatus::Suspended,
                'suspended_at' => now(),
            ]);

            if ($subscription = $customer->activeSubscription) {
                $subscription->update(['status' => SubscriptionStatus::Suspended]);
            }

            if ($credential = $customer->radiusCredential) {
                $updates = ['is_rejected' => true];
                if ($this->settings()->getIsolationMode() === 'group') {
                    $updates['active_group'] = config('radius.suspended_group', 'suspended');
                }
                $credential->update($updates);
            }

            $this->audit(
                storeId: $customer->store_id,
                customerId: $customer->id,
                actor: $actor,
                action: 'customer.suspended',
                auditable: $customer,
                before: $beforeState,
                after: ['status' => CustomerStatus::Suspended->value, 'reason' => $reason]
            );

            $this->outboxService->enqueueCustomerSync($customer, ['reason' => $reason]);
            $this->dispatchCoaDisconnect($customer->id);

            return $customer->fresh();
        });
    }

    /**
     * Flow 3b: Automated scheduler check for overdue invoices past due_date + grace_period_days.
     *
     * @return array{overdue_invoices: int, suspended_customers: int}
     */
    public function processOverdueInvoices(?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();

        $invoices = Invoice::with(['customer', 'subscription'])
            ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::Overdue])
            ->get();

        $overdueCount = 0;
        $suspendedCustomerIds = [];

        foreach ($invoices as $invoice) {
            $graceDays = $invoice->subscription?->effectiveGracePeriodDays()
                ?? $this->settings()->getGracePeriodDays();

            $cutoffDate = $invoice->due_date->copy()->startOfDay()->addDays($graceDays);
            if (! $cutoffDate->lt($asOf)) {
                continue;
            }

            if ($invoice->status !== InvoiceStatus::Overdue) {
                $invoice->update(['status' => InvoiceStatus::Overdue]);
                $overdueCount++;
            }

            $customer = $invoice->customer;
            if ($customer && $customer->status === CustomerStatus::Active && ! in_array($customer->id, $suspendedCustomerIds, true)) {
                $this->suspendCustomer($customer, null, "Overdue invoice {$invoice->invoice_number}");
                $suspendedCustomerIds[] = $customer->id;
            }
        }

        return [
            'overdue_invoices' => $overdueCount,
            'suspended_customers' => count($suspendedCustomerIds),
        ];
    }

    /**
     * Generate upcoming recurring invoices for active auto-renew subscriptions.
     */
    public function generateRecurringInvoices(?Carbon $asOf = null): int
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();

        $subscriptions = Subscription::with(['customer', 'internetPackage'])
            ->where('status', SubscriptionStatus::Active)
            ->where('auto_renew', true)
            ->whereNotNull('next_billing_date')
            ->whereDate('next_billing_date', '<=', $asOf->toDateString())
            ->get();

        $created = 0;

        foreach ($subscriptions as $subscription) {
            $hasOpenInvoice = Invoice::where('subscription_id', $subscription->id)
                ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::Overdue])
                ->exists();

            if ($hasOpenInvoice) {
                continue;
            }

            $package = $subscription->internetPackage;
            $periodStart = $subscription->current_period_end?->copy() ?? $asOf->copy();
            $periodEnd = $periodStart->copy()->addDays($package->billing_period_days);

            Invoice::create([
                'store_id' => $subscription->store_id,
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'internet_package_id' => $package->id,
                'invoice_number' => $this->generateInvoiceNumber($subscription->store_id),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'due_date' => $subscription->next_billing_date->toDateString(),
                'amount' => $package->price,
                'status' => InvoiceStatus::Unpaid,
            ]);

            $created++;
        }

        return $created;
    }

    /**
     * Flow 4: Change a customer's active internet package, update RADIUS group, and disconnect active session.
     */
    public function changePackage(
        Customer $customer,
        InternetPackage $newPackage,
        ?User $actor = null
    ): Subscription {
        if ($newPackage->store_id !== $customer->store_id) {
            throw new InvalidArgumentException('New package does not belong to the customer store.');
        }

        return DB::transaction(function () use ($customer, $newPackage, $actor) {
            $customer->loadMissing(['activeSubscription.internetPackage', 'radiusCredential']);
            $subscription = $customer->activeSubscription;
            if (! $subscription) {
                throw new InvalidArgumentException("Customer {$customer->id} has no subscription to update.");
            }

            $oldPackage = $subscription->internetPackage;
            $beforeState = [
                'package_id' => $oldPackage?->id,
                'package_name' => $oldPackage?->name,
                'radius_group_name' => $oldPackage?->radius_group_name,
            ];

            $subscription->update(['internet_package_id' => $newPackage->id]);

            if ($credential = $customer->radiusCredential) {
                $credential->update(['active_group' => $newPackage->radius_group_name]);
            }

            $this->audit(
                storeId: $customer->store_id,
                customerId: $customer->id,
                actor: $actor,
                action: 'subscription.package_changed',
                auditable: $subscription,
                before: $beforeState,
                after: [
                    'package_id' => $newPackage->id,
                    'package_name' => $newPackage->name,
                    'radius_group_name' => $newPackage->radius_group_name,
                ]
            );

            $this->outboxService->enqueueCustomerSync($customer, ['reason' => 'package_changed']);
            $this->dispatchCoaDisconnect($customer->id);

            return $subscription->fresh();
        });
    }

    /**
     * Flow 6: Soft-delete customer account, block RADIUS login immediately, and disconnect active session.
     */
    public function closeCustomerAccount(
        Customer $customer,
        ?User $actor = null,
        string $reason = 'Account closed'
    ): Customer {
        return DB::transaction(function () use ($customer, $actor, $reason) {
            $customer->loadMissing(['radiusCredential', 'activeSubscription']);
            $beforeState = ['status' => $customer->status->value];

            $customer->update([
                'status' => CustomerStatus::Closed,
                'closed_at' => now(),
            ]);

            if ($subscription = $customer->activeSubscription) {
                $subscription->update(['status' => SubscriptionStatus::Closed]);
                $subscription->delete();
            }

            if ($credential = $customer->radiusCredential) {
                $credential->update(['is_rejected' => true]);
            }

            Invoice::where('customer_id', $customer->id)
                ->whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::Overdue])
                ->update(['status' => InvoiceStatus::Void]);

            $this->audit(
                storeId: $customer->store_id,
                customerId: $customer->id,
                actor: $actor,
                action: 'customer.closed',
                auditable: $customer,
                before: $beforeState,
                after: ['status' => CustomerStatus::Closed->value, 'reason' => $reason]
            );

            $customer->delete();

            $this->outboxService->enqueueCustomerSync($customer, ['reason' => 'account_closed']);
            $this->dispatchCoaDisconnect($customer->id);

            return $customer->fresh();
        });
    }

    /**
     * Enqueue RADIUS row purge for closed soft-deleted customers past retention_days.
     */
    public function purgeClosedCustomers(?Carbon $asOf = null): int
    {
        $cutoff = ($asOf ?? now())->copy()->subDays($this->settings()->getRetentionDays());

        $customers = Customer::onlyTrashed()
            ->where('status', CustomerStatus::Closed)
            ->whereNotNull('closed_at')
            ->where('closed_at', '<=', $cutoff)
            ->get();

        foreach ($customers as $customer) {
            $this->outboxService->enqueueCustomerPurge($customer, ['reason' => 'retention_expired']);
        }

        return $customers->count();
    }

    private function settings(): RadiusSettingsService
    {
        return $this->settingsService ?? app(RadiusSettingsService::class);
    }

    private function dispatchCoaDisconnect(int $customerId): void
    {
        DB::afterCommit(function () use ($customerId) {
            DisconnectCustomerSessionJob::dispatch($customerId)
                ->onQueue(config('radius.queue', 'default'));
        });
    }

    private function generateInvoiceNumber(int $storeId): string
    {
        return sprintf('INV-%d-%s-%s', $storeId, now()->format('Ymd'), strtoupper(Str::random(6)));
    }

    private function audit(
        int $storeId,
        ?int $customerId,
        ?User $actor,
        string $action,
        object $auditable,
        ?array $before,
        ?array $after,
        ?string $notes = null
    ): void {
        BillingAuditLog::create([
            'store_id' => $storeId,
            'customer_id' => $customerId,
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'auditable_type' => $auditable::class,
            'auditable_id' => $auditable->id,
            'before_state' => $before,
            'after_state' => $after,
            'notes' => $notes,
        ]);
    }
}

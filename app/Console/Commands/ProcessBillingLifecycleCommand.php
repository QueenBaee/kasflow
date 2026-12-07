<?php

namespace App\Console\Commands;

use App\Services\BillingService;
use Illuminate\Console\Command;

class ProcessBillingLifecycleCommand extends Command
{
    protected $signature = 'kasflow:billing-process {--purge : Also purge closed customers past retention period}';

    protected $description = 'Generate recurring invoices and suspend overdue customers with CoA disconnect';

    public function handle(BillingService $billingService): int
    {
        $generated = $billingService->generateRecurringInvoices();
        $overdueResult = $billingService->processOverdueInvoices();

        $this->info("Generated {$generated} recurring invoice(s).");
        $this->info("Marked {$overdueResult['overdue_invoices']} invoice(s) overdue and suspended {$overdueResult['suspended_customers']} customer(s).");

        if ($this->option('purge')) {
            $purged = $billingService->purgeClosedCustomers();
            $this->info("Queued {$purged} closed customer(s) for RADIUS purge.");
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\MikrotikCoaService;
use App\Services\RadiusSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Dispatches an RFC 5176 CoA Disconnect-Request to MikroTik for a customer session.
 */
class DisconnectCustomerSessionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60];

    public function __construct(
        public readonly int $customerId,
        public readonly ?string $sessionId = null
    ) {
    }

    public function handle(MikrotikCoaService $coaService, ?RadiusSettingsService $settingsService = null): void
    {
        $settingsService ??= app(RadiusSettingsService::class);
        if (! $settingsService->getCoaConfig()['enabled']) {
            return;
        }

        $customer = Customer::withTrashed()->find($this->customerId);
        if (! $customer) {
            return;
        }

        $result = $coaService->disconnectCustomer($customer, $this->sessionId);

        // Retry only when MikroTik was unreachable (no response code); NAK means no active session or rejected.
        if (! $result['disconnected'] && $result['code'] === null) {
            throw new RuntimeException($result['message']);
        }
    }
}

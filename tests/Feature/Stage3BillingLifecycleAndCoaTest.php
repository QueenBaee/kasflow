<?php

use App\Contracts\RadiusCoaTransport;
use App\Enums\CustomerStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\DisconnectCustomerSessionJob;
use App\Models\BillingAuditLog;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\Invoice;
use App\Models\RadiusSyncLog;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MikrotikCoaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RadiusSchema;

uses(RefreshDatabase::class);

beforeEach(function () {
    RadiusSchema::createTables();
});

function createStoreAndPackages(): array
{
    $owner = User::factory()->create();
    $store = Store::create(['owner_id' => $owner->id, 'name' => 'NetFlow Store']);
    $store->users()->attach($owner->id, ['role' => 'owner']);

    $pkg10 = InternetPackage::create([
        'store_id' => $store->id,
        'name' => 'Paket 10M',
        'slug' => 'paket-10m',
        'radius_group_name' => "s{$store->id}-paket-10m",
        'rate_limit' => '10M/10M',
        'price' => 150000,
        'billing_period_days' => 30,
        'is_example' => false,
    ]);

    $pkg20 = InternetPackage::create([
        'store_id' => $store->id,
        'name' => 'Paket 20M',
        'slug' => 'paket-20m',
        'radius_group_name' => "s{$store->id}-paket-20m",
        'rate_limit' => '20M/20M',
        'price' => 250000,
        'billing_period_days' => 30,
        'is_example' => false,
    ]);

    return [$owner, $store, $pkg10, $pkg20];
}

function bindFakeCoaTransport(?int $responseCode = 41): object
{
    $fake = new class($responseCode) implements RadiusCoaTransport {
        public array $sentPackets = [];

        public function __construct(private ?int $responseCode)
        {
        }

        public function send(string $host, int $port, string $packet, int $timeoutSeconds): ?string
        {
            $this->sentPackets[] = compact('host', 'port', 'packet', 'timeoutSeconds');

            if ($this->responseCode === null) {
                return null;
            }

            $identifier = unpack('Ccode/Cid/nlen', substr($packet, 0, 4))['id'];

            return pack('CCn', $this->responseCode, $identifier, 20).str_repeat("\x00", 16);
        }
    };

    app()->instance(RadiusCoaTransport::class, $fake);

    return $fake;
}

test('flow 1 and flow 2 register customer blocked then activate and record income on payment', function () {
    $coa = bindFakeCoaTransport(41);
    [$owner, $store, $pkg10] = createStoreAndPackages();
    $billing = app(BillingService::class);

    $result = $billing->registerCustomer(
        store: $store,
        customerData: ['name' => 'Dewi Lestari', 'service_username' => 'dewi.net'],
        package: $pkg10,
        servicePassword: 'DewiSecretPassword',
        actor: $owner
    );

    $customer = $result['customer'];
    $invoice = $result['invoice'];
    $radius = DB::connection(config('radius.connection'));

    expect($customer->status)->toBe(CustomerStatus::Registered)
        ->and($invoice->status)->toBe(InvoiceStatus::Unpaid)
        ->and($radius->table('radcheck')->where('username', 'dewi.net')->where('attribute', 'Auth-Type')->value('value'))
        ->toBe('Reject')
        ->and($coa->sentPackets)->toHaveCount(0);

    // Pay initial invoice -> activates customer, creates Transaction, removes Reject, sets Expiration
    $paidInvoice = $billing->payInvoice($invoice, $owner, 'qris');

    expect($paidInvoice->status)->toBe(InvoiceStatus::Paid)
        ->and($paidInvoice->transaction_id)->not->toBeNull()
        ->and(Transaction::find($paidInvoice->transaction_id)->amount)->toBe('150000.00')
        ->and($customer->fresh()->status)->toBe(CustomerStatus::Active)
        ->and($radius->table('radcheck')->where('username', 'dewi.net')->where('attribute', 'Auth-Type')->exists())
        ->toBeFalse()
        ->and($radius->table('radcheck')->where('username', 'dewi.net')->where('attribute', 'Expiration')->exists())
        ->toBeTrue();
});

test('flow 3 automated overdue check suspends active customer and sends CoA disconnect', function () {
    $coa = bindFakeCoaTransport(41);
    [$owner, $store, $pkg10] = createStoreAndPackages();
    $billing = app(BillingService::class);

    $result = $billing->registerCustomer($store, [
        'name' => 'Budi Telat',
        'service_username' => 'budi.telat',
    ], $pkg10, 'Pass123', $owner);

    $billing->payInvoice($result['invoice'], $owner);

    // Create an overdue recurring invoice (due yesterday, grace period = 0 days)
    $overdueInvoice = Invoice::create([
        'store_id' => $store->id,
        'customer_id' => $result['customer']->id,
        'subscription_id' => $result['subscription']->id,
        'internet_package_id' => $pkg10->id,
        'invoice_number' => 'INV-OVERDUE-001',
        'period_start' => now()->subDays(31),
        'period_end' => now()->subDay(),
        'due_date' => now()->subDay()->toDateString(),
        'amount' => $pkg10->price,
        'status' => InvoiceStatus::Unpaid,
    ]);

    // Simulate active PPPoE session in radacct
    $radius = DB::connection(config('radius.connection'));
    $radius->table('radacct')->insert([
        'acctsessionid' => 'sess-8899',
        'acctuniqueid' => 'uniq-8899',
        'username' => 'budi.telat',
        'nasipaddress' => '192.168.88.1',
        'acctstarttime' => now()->subHour(),
        'framedipaddress' => '10.10.0.50',
    ]);

    $summary = $billing->processOverdueInvoices(now());

    expect($summary['overdue_invoices'])->toBe(1)
        ->and($summary['suspended_customers'])->toBe(1)
        ->and($overdueInvoice->fresh()->status)->toBe(InvoiceStatus::Overdue)
        ->and($result['customer']->fresh()->status)->toBe(CustomerStatus::Suspended)
        ->and($radius->table('radcheck')->where('username', 'budi.telat')->where('attribute', 'Auth-Type')->value('value'))
        ->toBe('Reject')
        ->and($coa->sentPackets)->toHaveCount(1);

    $coaLog = RadiusSyncLog::where('customer_id', $result['customer']->id)
        ->where('operation', 'coa_disconnect')
        ->latest('id')
        ->first();

    expect($coaLog)->not->toBeNull()
        ->and($coaLog->status)->toBe('success')
        ->and($coaLog->after_state['disconnected'])->toBeTrue();
});

test('coa failure keeps radius reject synced logs failure and throws for retry', function () {
    bindFakeCoaTransport(null); // Timeout / unreachable router
    [$owner, $store, $pkg10] = createStoreAndPackages();
    $billing = app(BillingService::class);

    $result = $billing->registerCustomer($store, [
        'name' => 'Router Down',
        'service_username' => 'router.down',
    ], $pkg10, 'Pass123', $owner);

    $billing->payInvoice($result['invoice'], $owner);

    $coaService = app(MikrotikCoaService::class);
    $job = new DisconnectCustomerSessionJob($result['customer']->id);

    expect(fn () => $job->handle($coaService))->toThrow(RuntimeException::class);

    $coaLog = RadiusSyncLog::where('customer_id', $result['customer']->id)
        ->where('operation', 'coa_disconnect')
        ->latest('id')
        ->first();

    expect($coaLog->status)->toBe('failed')
        ->and($coaLog->after_state['disconnected'])->toBeFalse();
});

test('flow 4 and flow 6 change package updates group with CoA and close account soft deletes and purges after retention', function () {
    $coa = bindFakeCoaTransport(41);
    [$owner, $store, $pkg10, $pkg20] = createStoreAndPackages();
    $billing = app(BillingService::class);

    $result = $billing->registerCustomer($store, [
        'name' => 'Tono Upgrade',
        'service_username' => 'tono.up',
    ], $pkg10, 'TonoPass', $owner);
    $billing->payInvoice($result['invoice'], $owner);

    $billing->changePackage($result['customer']->fresh(), $pkg20, $owner);
    $radius = DB::connection(config('radius.connection'));

    expect($radius->table('radusergroup')->where('username', 'tono.up')->value('groupname'))
        ->toBe($pkg20->radius_group_name)
        ->and($coa->sentPackets)->toHaveCount(1)
        ->and(BillingAuditLog::where('action', 'subscription.package_changed')->where('customer_id', $result['customer']->id)->exists())
        ->toBeTrue();

    // Flow 6: Close customer account
    $billing->closeCustomerAccount($result['customer']->fresh(), $owner, 'Customer requested termination');

    expect(Customer::find($result['customer']->id))->toBeNull()
        ->and(Customer::withTrashed()->find($result['customer']->id)->status)->toBe(CustomerStatus::Closed)
        ->and($radius->table('radcheck')->where('username', 'tono.up')->where('attribute', 'Auth-Type')->value('value'))
        ->toBe('Reject')
        ->and($coa->sentPackets)->toHaveCount(2);

    // Retention purge only executes after retention_days (default 90)
    expect($billing->purgeClosedCustomers(now()))->toBe(0)
        ->and($radius->table('radcheck')->where('username', 'tono.up')->exists())->toBeTrue();

    $purged = $billing->purgeClosedCustomers(now()->addDays(91));

    expect($purged)->toBe(1)
        ->and($radius->table('radcheck')->where('username', 'tono.up')->exists())->toBeFalse()
        ->and($radius->table('radusergroup')->where('username', 'tono.up')->exists())->toBeFalse();
});

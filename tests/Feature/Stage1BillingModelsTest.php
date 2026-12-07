<?php

use App\Enums\BillingCycle;
use App\Enums\CustomerStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\SyncStatus;
use App\Models\BillingAuditLog;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\Invoice;
use App\Models\RadiusCredential;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\InternetPackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function createTestStore(): array
{
    $owner = User::factory()->create();
    $store = Store::create([
        'owner_id' => $owner->id,
        'name' => 'ISP Test Store',
    ]);
    $store->users()->attach($owner->id, ['role' => 'owner']);

    return [$owner, $store];
}

test('radius config uses separate database and zero grace period by default', function () {
    expect(config('radius.connection'))->toBe('radius')
        ->and(config('database.connections.radius'))->toBeArray()
        ->and(config('radius.isolation_mode'))->toBe('reject')
        ->and(config('radius.grace_period_days'))->toBe(0)
        ->and(config('radius.service_type'))->toBe('pppoe');
});

test('transactions and customers use soft deletes instead of hard delete', function () {
    [$owner, $store] = createTestStore();

    $transaction = Transaction::create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'type' => 'income',
        'amount' => 150000,
        'transaction_date' => now()->toDateString(),
    ]);

    $customer = Customer::create([
        'store_id' => $store->id,
        'name' => 'Budi Santoso',
        'service_username' => 'budi01',
    ]);

    $transaction->delete();
    $customer->delete();

    expect(Transaction::find($transaction->id))->toBeNull()
        ->and(Transaction::withTrashed()->find($transaction->id))->not->toBeNull()
        ->and(Customer::find($customer->id))->toBeNull()
        ->and(Customer::withTrashed()->find($customer->id))->not->toBeNull();
});

test('radius credentials are encrypted in database and hidden from array output', function () {
    [, $store] = createTestStore();

    $customer = Customer::create([
        'store_id' => $store->id,
        'name' => 'Siti Aminah',
        'service_username' => 'siti.pppoe',
    ]);

    $credential = new RadiusCredential([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'username' => $customer->service_username,
        'active_group' => 'contoh-paket-10m',
        'is_rejected' => true,
    ]);
    $credential->setPlainPassword('SecretPPPoE#123');
    $credential->save();

    $rawValue = DB::table('radius_credentials')
        ->where('id', $credential->id)
        ->value('password_encrypted');

    expect($rawValue)->not->toBe('SecretPPPoE#123')
        ->and(str_starts_with($rawValue, '$2y$'))->toBeFalse()
        ->and($credential->fresh()->getDecryptedPassword())->toBe('SecretPPPoE#123')
        ->and($credential->fresh()->toArray())->not->toHaveKey('password_encrypted');
});

test('internet package seeder creates configurable illustrative example packages', function () {
    [, $store] = createTestStore();

    (new InternetPackageSeeder())->seedForStore($store);

    $packages = InternetPackage::where('store_id', $store->id)->get();

    expect($packages)->toHaveCount(count(config('radius.example_packages')))
        ->and($packages->every(fn (InternetPackage $pkg) => $pkg->is_example === true))->toBeTrue();

    $first = $packages->first();
    $replyAttributes = $first->toRadiusGroupReplyAttributes();

    expect($replyAttributes)->toContain([
        'attribute' => 'Mikrotik-Rate-Limit',
        'op' => ':=',
        'value' => $first->rate_limit,
    ]);
});

test('customer subscription invoice and audit log relationships work together', function () {
    [$owner, $store] = createTestStore();

    $package = InternetPackage::create([
        'store_id' => $store->id,
        'name' => 'Custom Paket 15M',
        'slug' => 'custom-15m',
        'radius_group_name' => "s{$store->id}-custom-15m",
        'rate_limit' => '15M/15M',
        'price' => 200000,
        'billing_cycle' => BillingCycle::Monthly,
        'billing_period_days' => 30,
        'is_example' => false,
    ]);

    $customer = Customer::create([
        'store_id' => $store->id,
        'name' => 'Andi Wijaya',
        'phone' => '08123456789',
        'address' => 'Jl. Merdeka No. 10',
        'service_username' => 'andi-pppoe',
        'status' => CustomerStatus::Registered,
        'sync_status' => SyncStatus::Pending,
    ]);

    $subscription = Subscription::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'internet_package_id' => $package->id,
        'status' => SubscriptionStatus::Pending,
        'grace_period_days' => 0,
    ]);

    $invoice = Invoice::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'subscription_id' => $subscription->id,
        'internet_package_id' => $package->id,
        'invoice_number' => 'INV-202612-0001',
        'period_start' => now(),
        'period_end' => now()->addDays(30),
        'due_date' => now()->toDateString(),
        'amount' => $package->price,
        'status' => InvoiceStatus::Unpaid,
    ]);

    $audit = BillingAuditLog::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'actor_user_id' => $owner->id,
        'action' => 'customer.created',
        'auditable_type' => Customer::class,
        'auditable_id' => $customer->id,
        'after_state' => ['status' => 'registered'],
    ]);

    expect($customer->activeSubscription->id)->toBe($subscription->id)
        ->and($subscription->internetPackage->id)->toBe($package->id)
        ->and($subscription->effectiveGracePeriodDays())->toBe(0)
        ->and($invoice->customer->id)->toBe($customer->id)
        ->and($invoice->totalAmount())->toBe(200000.0)
        ->and($audit->actor->id)->toBe($owner->id);
});

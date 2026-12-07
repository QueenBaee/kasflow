<?php

use App\Enums\CustomerStatus;
use App\Enums\OutboxStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\SyncStatus;
use App\Jobs\SyncOutboxItemJob;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\RadiusCredential;
use App\Models\RadiusSyncLog;
use App\Models\RadiusSyncOutbox;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\User;
use App\Services\RadiusOutboxService;
use App\Services\RadiusSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RadiusSchema;

uses(RefreshDatabase::class);

beforeEach(function () {
    RadiusSchema::createTables();
});

function radiusDb()
{
    return DB::connection(config('radius.connection', 'radius'));
}

function seedCustomerWithPackage(CustomerStatus $status = CustomerStatus::Registered, bool $rejected = true): array
{
    $owner = User::factory()->create();
    $store = Store::create(['owner_id' => $owner->id, 'name' => 'Radius ISP']);
    $store->users()->attach($owner->id, ['role' => 'owner']);

    $package = InternetPackage::create([
        'store_id' => $store->id,
        'name' => 'Configurable 10M',
        'slug' => 'cfg-10m',
        'radius_group_name' => "s{$store->id}-cfg-10m",
        'rate_limit' => '10M/10M',
        'price' => 150000,
        'acct_interim_interval' => 300,
        'is_example' => false,
    ]);

    $customer = Customer::create([
        'store_id' => $store->id,
        'name' => 'Rina Kusuma',
        'service_username' => 'rina.pppoe',
        'status' => $status,
    ]);

    Subscription::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'internet_package_id' => $package->id,
        'status' => $status === CustomerStatus::Active ? SubscriptionStatus::Active : SubscriptionStatus::Pending,
    ]);

    $credential = new RadiusCredential([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'username' => 'rina.pppoe',
        'active_group' => $package->radius_group_name,
        'is_rejected' => $rejected,
        'expiration_at' => $rejected ? null : now()->addDays(30),
        'reply_attributes' => [
            ['attribute' => 'Framed-IP-Address', 'op' => ':=', 'value' => '10.10.10.25'],
        ],
    ]);
    $credential->setPlainPassword('RinaPass!99');
    $credential->save();

    return [$store, $package, $customer, $credential];
}

test('outbox and queue job sync customer to radcheck radreply radusergroup and radgroupreply idempotently', function () {
    [$store, $package, $customer] = seedCustomerWithPackage(CustomerStatus::Active, false);

    $outboxService = app(RadiusOutboxService::class);

    DB::transaction(function () use ($outboxService, $customer) {
        $outboxService->enqueueCustomerSync($customer);
    });

    // Running a second sync directly should produce identical rows with zero duplicates
    app(RadiusSyncService::class)->syncCustomer($customer->fresh());

    $radcheck = radiusDb()->table('radcheck')->where('username', 'rina.pppoe')->get();
    $radreply = radiusDb()->table('radreply')->where('username', 'rina.pppoe')->get();
    $radusergroup = radiusDb()->table('radusergroup')->where('username', 'rina.pppoe')->get();
    $radgroupreply = radiusDb()->table('radgroupreply')->where('groupname', $package->radius_group_name)->get();

    expect($radcheck->where('attribute', 'Cleartext-Password')->count())->toBe(1)
        ->and($radcheck->firstWhere('attribute', 'Cleartext-Password')->value)->toBe('RinaPass!99')
        ->and($radcheck->where('attribute', 'Auth-Type')->count())->toBe(0)
        ->and($radcheck->where('attribute', 'Expiration')->count())->toBe(1)
        ->and($radreply->count())->toBe(1)
        ->and($radreply->first()->value)->toBe('10.10.10.25')
        ->and($radusergroup->count())->toBe(1)
        ->and($radusergroup->first()->groupname)->toBe($package->radius_group_name)
        ->and($radgroupreply->firstWhere('attribute', 'Mikrotik-Rate-Limit')->value)->toBe('10M/10M');

    $outbox = RadiusSyncOutbox::where('customer_id', $customer->id)->first();
    $log = RadiusSyncLog::where('customer_id', $customer->id)->latest('id')->first();

    expect($outbox->status)->toBe(OutboxStatus::Completed)
        ->and($customer->fresh()->sync_status)->toBe(SyncStatus::Synced)
        ->and($log->status)->toBe('success')
        ->and(json_encode($log->after_state))->not->toContain('RinaPass!99');
});

test('new registered customer is synced with Auth-Type Reject so login is blocked until payment', function () {
    [, , $customer] = seedCustomerWithPackage(CustomerStatus::Registered, true);

    app(RadiusSyncService::class)->syncCustomer($customer);

    $rejectRow = radiusDb()->table('radcheck')
        ->where('username', 'rina.pppoe')
        ->where('attribute', 'Auth-Type')
        ->first();

    expect($rejectRow)->not->toBeNull()
        ->and($rejectRow->value)->toBe('Reject');
});

test('reconciliation detects manual tampering and repairs radius tables to match kasflow', function () {
    [$store, $package, $customer] = seedCustomerWithPackage(CustomerStatus::Active, false);

    $syncService = app(RadiusSyncService::class);
    $syncService->syncCustomer($customer);

    // Simulate manual tampering in FreeRADIUS DB
    radiusDb()->table('radusergroup')
        ->where('username', 'rina.pppoe')
        ->update(['groupname' => 'tampered-group']);

    radiusDb()->table('radcheck')->insert([
        'username' => 'orphan.user',
        'attribute' => 'Cleartext-Password',
        'op' => ':=',
        'value' => 'hacked',
    ]);

    $report = $syncService->reconcileStore($store, repair: false);
    $orphans = $syncService->findOrphanUsernames(repair: false);

    expect($report['discrepancies'])->toHaveCount(1)
        ->and($report['discrepancies'][0]['username'])->toBe('rina.pppoe')
        ->and($orphans)->toContain('orphan.user');

    $repairedReport = $syncService->reconcileStore($store, repair: true);
    $syncService->findOrphanUsernames(repair: true);

    expect($repairedReport['repaired'])->toBe(1)
        ->and(radiusDb()->table('radusergroup')->where('username', 'rina.pppoe')->value('groupname'))
        ->toBe($package->radius_group_name)
        ->and(radiusDb()->table('radcheck')->where('username', 'orphan.user')->exists())
        ->toBeFalse();
});

test('sync failure marks customer sync_status as failed and logs the error', function () {
    [$store, , $customer] = seedCustomerWithPackage(CustomerStatus::Active, false);
    $customer->radiusCredential()->forceDelete();

    $outbox = RadiusSyncOutbox::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'operation' => 'sync_customer',
        'status' => OutboxStatus::Pending,
    ]);

    $job = new SyncOutboxItemJob($outbox->id);

    expect(fn () => $job->handle(app(RadiusSyncService::class)))
        ->toThrow(RuntimeException::class);

    $job->failed(new RuntimeException('No credential'));

    expect($customer->fresh()->sync_status)->toBe(SyncStatus::Failed)
        ->and($outbox->fresh()->status)->toBe(OutboxStatus::Failed)
        ->and(RadiusSyncLog::where('customer_id', $customer->id)->where('status', 'failed')->exists())->toBeTrue();
});

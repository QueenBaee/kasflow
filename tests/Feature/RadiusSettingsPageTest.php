<?php

use App\Contracts\RadiusCoaTransport;
use App\Enums\CustomerStatus;
use App\Models\BillingAuditLog;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\User;
use App\Services\BillingService;
use App\Services\MikrotikCoaService;
use App\Services\RadiusSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\RadiusSchema;

uses(RefreshDatabase::class);

function createOwnerAndCashier(): array
{
    $owner = User::factory()->create();
    $cashier = User::factory()->create();

    $store = Store::create([
        'owner_id' => $owner->id,
        'name' => 'Radius Settings Store',
    ]);
    $store->users()->attach($owner->id, ['role' => 'owner']);
    $store->users()->attach($cashier->id, ['role' => 'cashier']);

    return [$owner, $cashier, $store];
}

test('owner can open radius settings page with config fallback and no secrets exposed', function () {
    [$owner] = createOwnerAndCashier();

    $response = $this->actingAs($owner)->get('/settings/radius');

    $response->assertStatus(200)
        ->assertInertia(fn (Assert $page) => $page
            ->component('Owner/Settings/Radius')
            ->where('settings.db_host', '127.0.0.1')
            ->where('settings.coa_port', 3799)
            ->where('settings.service_type', 'pppoe')
            ->missing('settings.db_password')
            ->missing('settings.coa_secret')
        );
});

test('cashier receives 403 forbidden on radius settings view update and test', function () {
    [, $cashier] = createOwnerAndCashier();

    $this->actingAs($cashier)
        ->get('/settings/radius')
        ->assertStatus(403);

    $this->actingAs($cashier)
        ->put('/settings/radius', [])
        ->assertStatus(403);

    $this->actingAs($cashier)
        ->post('/settings/radius/test', [])
        ->assertStatus(403);
});

test('radius settings validation enforces host port range non-negative days and coa secret', function () {
    [$owner] = createOwnerAndCashier();

    $response = $this->actingAs($owner)->put('/settings/radius', [
        'db_host' => '',
        'db_port' => 70000,
        'db_database' => 'radius',
        'db_username' => 'radius',
        'coa_enabled' => true,
        'coa_host' => '',
        'coa_port' => 0,
        'coa_secret' => '',
        'service_type' => 'pppoe',
        'isolation_mode' => 'reject',
        'grace_period_days' => -1,
        'retention_days' => -5,
    ]);

    $response->assertSessionHasErrors([
        'db_host',
        'db_port',
        'coa_host',
        'coa_port',
        'coa_secret',
        'grace_period_days',
        'retention_days',
    ]);
});

test('saving radius settings encrypts secrets writes masked audit log and preserves existing secrets', function () {
    [$owner, , $store] = createOwnerAndCashier();

    $response = $this->actingAs($owner)->put('/settings/radius', [
        'db_host' => '10.20.30.40',
        'db_port' => 3307,
        'db_database' => 'freeradius_prod',
        'db_username' => 'raduser',
        'db_password' => 'SuperSecretDbPass!99',
        'coa_enabled' => true,
        'coa_host' => '192.168.88.1',
        'coa_port' => 3799,
        'coa_secret' => 'MikrotikSecret!88',
        'service_type' => 'hotspot',
        'isolation_mode' => 'group',
        'grace_period_days' => 3,
        'retention_days' => 60,
    ]);

    $response->assertRedirect(route('settings.radius.edit'))
        ->assertSessionHas('success');

    $rawDbPass = DB::table('settings')->where('key', 'radius.db_password')->value('value');
    $rawCoaSecret = DB::table('settings')->where('key', 'radius.coa_secret')->value('value');

    expect($rawDbPass)->not->toBe('SuperSecretDbPass!99')
        ->and($rawCoaSecret)->not->toBe('MikrotikSecret!88')
        ->and(Setting::where('key', 'radius.db_password')->first()->getDecryptedValue())->toBe('SuperSecretDbPass!99')
        ->and(Setting::where('key', 'radius.coa_secret')->first()->getDecryptedValue())->toBe('MikrotikSecret!88');

    $audit = BillingAuditLog::where('action', 'radius_settings.updated')
        ->where('store_id', $store->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->after_state['db_password'])->toBe('***')
        ->and($audit->after_state['coa_secret'])->toBe('***')
        ->and(json_encode($audit->toArray()))->not->toContain('SuperSecretDbPass!99')
        ->and(json_encode($audit->toArray()))->not->toContain('MikrotikSecret!88');

    // Updating another field with blank password/secret keeps stored encrypted secrets intact
    $this->actingAs($owner)->put('/settings/radius', [
        'db_host' => '10.20.30.41',
        'db_port' => 3307,
        'db_database' => 'freeradius_prod',
        'db_username' => 'raduser',
        'db_password' => '',
        'coa_enabled' => true,
        'coa_host' => '192.168.88.1',
        'coa_port' => 3799,
        'coa_secret' => '',
        'service_type' => 'pppoe',
        'isolation_mode' => 'reject',
        'grace_period_days' => 5,
        'retention_days' => 90,
    ])->assertRedirect(route('settings.radius.edit'));

    $effective = app(RadiusSettingsService::class)->getEffective();
    expect($effective['db_host'])->toBe('10.20.30.41')
        ->and($effective['db_password'])->toBe('SuperSecretDbPass!99')
        ->and($effective['coa_secret'])->toBe('MikrotikSecret!88')
        ->and($effective['grace_period_days'])->toBe(5);
});

test('billing and coa services read database settings before config fallback', function () {
    [$owner, , $store] = createOwnerAndCashier();

    // Save grace_period_days = 5 and coa_enabled = false in DB
    app(RadiusSettingsService::class)->save([
        'db_host' => '127.0.0.1',
        'db_port' => 3306,
        'db_database' => 'radius',
        'db_username' => 'radius',
        'coa_enabled' => false,
        'coa_host' => '192.168.88.1',
        'coa_port' => 3799,
        'service_type' => 'pppoe',
        'isolation_mode' => 'reject',
        'grace_period_days' => 5,
        'retention_days' => 90,
    ], $owner);

    $package = InternetPackage::create([
        'store_id' => $store->id,
        'name' => 'Paket Uji',
        'slug' => 'paket-uji',
        'radius_group_name' => "s{$store->id}-paket-uji",
        'rate_limit' => '10M/10M',
        'price' => 100000,
    ]);

    $customer = Customer::create([
        'store_id' => $store->id,
        'name' => 'Pelanggan Uji',
        'service_username' => 'uji01',
        'status' => CustomerStatus::Active,
    ]);

    $subscription = Subscription::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'internet_package_id' => $package->id,
    ]);

    // Due 2 days ago: config fallback is 0 days, but DB setting is 5 days -> should NOT suspend yet
    Invoice::create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'subscription_id' => $subscription->id,
        'internet_package_id' => $package->id,
        'invoice_number' => 'INV-DB-GRACE-1',
        'period_start' => now()->subMonth(),
        'period_end' => now()->subDays(2),
        'due_date' => now()->subDays(2)->toDateString(),
        'amount' => 100000,
    ]);

    $overdueSummary = app(BillingService::class)->processOverdueInvoices(now());
    expect($overdueSummary['suspended_customers'])->toBe(0);

    $coaResult = app(MikrotikCoaService::class)->disconnectCustomer($customer);
    expect($coaResult['disconnected'])->toBeFalse()
        ->and($coaResult['message'])->toContain('disabled');
});

test('test connection endpoint reports db tables and coa status without exposing secrets', function () {
    [$owner] = createOwnerAndCashier();
    RadiusSchema::createTables();

    $fakeTransport = new class implements RadiusCoaTransport {
        public function send(string $host, int $port, string $packet, int $timeoutSeconds): ?string
        {
            $id = unpack('Ccode/Cid/nlen', substr($packet, 0, 4))['id'];

            return pack('CCn', 42, $id, 20).str_repeat("\x00", 16);
        }
    };
    app()->instance(RadiusCoaTransport::class, $fakeTransport);

    $response = $this->actingAs($owner)->postJson('/settings/radius/test', [
        'db_host' => '127.0.0.1',
        'db_port' => 3306,
        'db_database' => ':memory:',
        'db_username' => 'radius',
        'db_password' => 'SecretShouldNotAppear',
        'coa_enabled' => true,
        'coa_host' => '127.0.0.1',
        'coa_port' => 3799,
        'coa_secret' => 'CoaSecretShouldNotAppear',
    ]);

    // When testing with explicit MySQL host on test env without SQLite override, check service method directly for SQLite tables + CoA
    $results = app(RadiusSettingsService::class)->testConnection([
        'coa_enabled' => true,
        'coa_host' => '127.0.0.1',
        'coa_port' => 3799,
        'coa_secret' => 'CoaSecretShouldNotAppear',
    ]);

    expect($results['overall_ok'])->toBeTrue()
        ->and($results['db_connection']['ok'])->toBeTrue()
        ->and($results['tables']['ok'])->toBeTrue()
        ->and($results['tables']['items'])->toHaveCount(6)
        ->and($results['coa']['ok'])->toBeTrue()
        ->and(json_encode($results))->not->toContain('CoaSecretShouldNotAppear');

    // Endpoint itself must return structured payload without secrets even when DB fails
    $response->assertStatus(200)
        ->assertJsonStructure([
            'overall_ok',
            'db_connection' => ['ok', 'message'],
            'tables' => ['ok', 'items', 'missing', 'message'],
            'coa' => ['ok', 'message'],
        ]);

    expect($response->getContent())->not->toContain('SecretShouldNotAppear')
        ->and($response->getContent())->not->toContain('CoaSecretShouldNotAppear');
});

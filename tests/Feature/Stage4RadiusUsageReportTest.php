<?php

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Services\RadiusUsageReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RadiusSchema;

uses(RefreshDatabase::class);

beforeEach(function () {
    RadiusSchema::createTables();
});

test('usage report service reads customer duration upload download and session history from radacct', function () {
    $owner = User::factory()->create();
    $storeA = Store::create(['owner_id' => $owner->id, 'name' => 'Store A']);
    $storeB = Store::create(['owner_id' => $owner->id, 'name' => 'Store B']);

    $custA1 = Customer::create([
        'store_id' => $storeA->id,
        'name' => 'Customer A1',
        'service_username' => 'cust.a1',
    ]);
    $custB1 = Customer::create([
        'store_id' => $storeB->id,
        'name' => 'Customer B1',
        'service_username' => 'cust.b1',
    ]);

    $radius = DB::connection(config('radius.connection'));

    // Closed session + active interim session for cust.a1, plus separate tenant cust.b1
    $radius->table('radacct')->insert([
        [
            'acctsessionid' => 's1',
            'acctuniqueid' => 'u1',
            'username' => 'cust.a1',
            'nasipaddress' => '192.168.88.1',
            'acctstarttime' => now()->subDays(2)->toDateTimeString(),
            'acctstoptime' => now()->subDays(2)->addHour()->toDateTimeString(),
            'acctsessiontime' => 3600,
            'acctinputoctets' => 1000000,
            'acctoutputoctets' => 5000000,
            'framedipaddress' => '10.0.0.10',
            'acctterminatecause' => 'User-Request',
        ],
        [
            'acctsessionid' => 's2',
            'acctuniqueid' => 'u2',
            'username' => 'cust.a1',
            'nasipaddress' => '192.168.88.1',
            'acctstarttime' => now()->subMinutes(30)->toDateTimeString(),
            'acctstoptime' => null,
            'acctsessiontime' => 1800,
            'acctinputoctets' => 500000,
            'acctoutputoctets' => 2500000,
            'framedipaddress' => '10.0.0.11',
            'acctterminatecause' => '',
        ],
        [
            'acctsessionid' => 's3',
            'acctuniqueid' => 'u3',
            'username' => 'cust.b1',
            'nasipaddress' => '192.168.88.2',
            'acctstarttime' => now()->subHours(2)->toDateTimeString(),
            'acctstoptime' => null,
            'acctsessiontime' => 7200,
            'acctinputoctets' => 999999,
            'acctoutputoctets' => 8888888,
            'framedipaddress' => '10.0.1.20',
            'acctterminatecause' => '',
        ],
    ]);

    $reports = app(RadiusUsageReportService::class);

    $summary = $reports->customerUsageSummary($custA1);
    expect($summary['total_sessions'])->toBe(2)
        ->and($summary['active_sessions'])->toBe(1)
        ->and($summary['total_duration_seconds'])->toBe(5400)
        ->and($summary['upload_bytes'])->toBe(1500000)
        ->and($summary['download_bytes'])->toBe(7500000)
        ->and($summary['total_bytes'])->toBe(9000000)
        ->and($summary['last_framed_ip'])->toBe('10.0.0.11');

    $sessions = $reports->customerSessions($custA1);
    expect($sessions->total())->toBe(2)
        ->and($sessions->items()[0]->acctsessionid)->toBe('s2');

    // Tenant isolation checks for Store A vs Store B
    $storeASummary = $reports->storeUsageSummary($storeA);
    $storeAActive = $reports->storeActiveSessions($storeA);

    expect($storeASummary['total_sessions'])->toBe(2)
        ->and($storeASummary['total_bytes'])->toBe(9000000)
        ->and($storeAActive)->toHaveCount(1)
        ->and($storeAActive->first()->username)->toBe('cust.a1');

    // Date range filter excludes older session s1
    $todaySummary = $reports->customerUsageSummary($custA1, now(), now());
    expect($todaySummary['total_sessions'])->toBe(1)
        ->and($todaySummary['total_bytes'])->toBe(3000000);
});

<?php

use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('report service excludes soft-deleted transactions from daily weekly and monthly totals', function () {
    $owner = User::factory()->create();
    $store = Store::create([
        'owner_id' => $owner->id,
        'name' => 'Soft Delete Report Store',
    ]);
    $store->users()->attach($owner->id, ['role' => 'owner']);

    $today = now()->toDateString();

    $activeIncome = Transaction::create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'type' => 'income',
        'amount' => 100000,
        'transaction_date' => $today,
    ]);

    $deletedIncome = Transaction::create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'type' => 'income',
        'amount' => 250000,
        'transaction_date' => $today,
    ]);

    // SQLite stores Eloquent's 'date' cast as 'Y-m-d 00:00:00', whereas MySQL DATE stores 'Y-m-d'.
    // Normalize the stored column format here so ReportService's existing query syntax runs identically on SQLite.
    DB::table('transactions')
        ->whereIn('id', [$activeIncome->id, $deletedIncome->id])
        ->update(['transaction_date' => $today]);

    $deletedIncome->delete();

    $reports = app(ReportService::class);

    $daily = $reports->dailyReport($store->id, $today);
    $weekly = $reports->weeklyReport($store->id, now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString());
    $monthly = $reports->monthlyReport($store->id, (int) now()->month, (int) now()->year);

    expect($activeIncome->fresh()->deleted_at)->toBeNull()
        ->and($deletedIncome->fresh()->deleted_at)->not->toBeNull()
        ->and($daily['total_income'])->toBe(100000.0)
        ->and($daily['income_count'])->toBe(1)
        ->and($weekly['total_income'])->toBe(100000.0)
        ->and($weekly['income_count'])->toBe(1)
        ->and($monthly['total_income'])->toBe(100000.0)
        ->and($monthly['income_count'])->toBe(1);
});

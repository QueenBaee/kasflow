<?php

namespace Database\Seeders;

use App\Models\InternetPackage;
use App\Models\Store;
use Illuminate\Database\Seeder;

/**
 * Seeds illustrative example internet packages from config('radius.example_packages').
 *
 * CATATAN: Paket yang di-seed oleh class ini HANYA CONTOH ILUSTRATIF (is_example = true),
 * bukan paket nyata klien. Ganti konfigurasi di config/radius.php atau buat paket melalui
 * aplikasi sebelum digunakan di produksi.
 */
class InternetPackageSeeder extends Seeder
{
    public function run(?int $storeId = null): void
    {
        $store = $storeId ? Store::find($storeId) : Store::first();
        if (! $store) {
            return;
        }

        $this->seedForStore($store);
    }

    public function seedForStore(Store $store): void
    {
        $examples = config('radius.example_packages', []);

        foreach ($examples as $package) {
            InternetPackage::updateOrCreate(
                [
                    'store_id' => $store->id,
                    'slug' => $package['slug'],
                ],
                [
                    'name' => $package['name'],
                    'radius_group_name' => "s{$store->id}-{$package['radius_group_name']}",
                    'rate_limit' => $package['rate_limit'],
                    'price' => $package['price'],
                    'billing_cycle' => $package['billing_cycle'],
                    'billing_period_days' => $package['billing_period_days'],
                    'acct_interim_interval' => $package['acct_interim_interval'] ?? null,
                    'session_timeout' => $package['session_timeout'] ?? null,
                    'framed_pool' => $package['framed_pool'] ?? null,
                    'is_active' => true,
                    'is_example' => (bool) ($package['is_example'] ?? true),
                ]
            );
        }
    }
}

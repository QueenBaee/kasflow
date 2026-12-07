<?php

namespace App\Providers;

use App\Contracts\RadiusCoaTransport;
use App\Models\Setting;
use App\Models\Store;
use App\Policies\RadiusSettingPolicy;
use App\Policies\StorePolicy;
use App\Services\UdpRadiusCoaTransport;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(RadiusCoaTransport::class, UdpRadiusCoaTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Store::class, StorePolicy::class);
        Gate::policy(Setting::class, RadiusSettingPolicy::class);
    }
}

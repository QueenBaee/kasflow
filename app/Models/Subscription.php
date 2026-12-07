<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Services\RadiusSettingsService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Customer subscription linking a customer to an internet package and billing period.
 */
class Subscription extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'store_id',
        'customer_id',
        'internet_package_id',
        'status',
        'started_at',
        'current_period_start',
        'current_period_end',
        'next_billing_date',
        'grace_period_days',
        'auto_renew',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'started_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'next_billing_date' => 'date',
            'grace_period_days' => 'integer',
            'auto_renew' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function internetPackage(): BelongsTo
    {
        return $this->belongsTo(InternetPackage::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function effectiveGracePeriodDays(): int
    {
        return $this->grace_period_days ?? app(RadiusSettingsService::class)->getGracePeriodDays();
    }
}

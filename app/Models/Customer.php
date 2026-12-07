<?php

namespace App\Models;

use App\Enums\CustomerStatus;
use App\Enums\SyncStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Internet service customer owned by a Kasflow store (source of truth).
 */
class Customer extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'store_id',
        'name',
        'phone',
        'email',
        'address',
        'service_username',
        'status',
        'sync_status',
        'sync_error',
        'last_synced_at',
        'activated_at',
        'suspended_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CustomerStatus::class,
            'sync_status' => SyncStatus::class,
            'last_synced_at' => 'datetime',
            'activated_at' => 'datetime',
            'suspended_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function radiusCredential(): HasOne
    {
        return $this->hasOne(RadiusCredential::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}

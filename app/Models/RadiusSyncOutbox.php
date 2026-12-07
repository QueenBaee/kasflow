<?php

namespace App\Models;

use App\Enums\OutboxStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Transactional outbox item representing a pending RADIUS synchronization task.
 */
class RadiusSyncOutbox extends Model
{
    protected $table = 'radius_sync_outbox';

    protected $fillable = [
        'store_id',
        'customer_id',
        'internet_package_id',
        'operation',
        'payload',
        'status',
        'attempts',
        'last_error',
        'available_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => OutboxStatus::class,
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function internetPackage(): BelongsTo
    {
        return $this->belongsTo(InternetPackage::class)->withTrashed();
    }
}

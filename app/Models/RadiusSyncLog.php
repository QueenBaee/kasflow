<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit log entry for every FreeRADIUS synchronization operation.
 */
class RadiusSyncLog extends Model
{
    protected $fillable = [
        'store_id',
        'customer_id',
        'outbox_id',
        'username',
        'operation',
        'before_state',
        'after_state',
        'status',
        'error_message',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'before_state' => 'array',
            'after_state' => 'array',
            'executed_at' => 'datetime',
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

    public function outbox(): BelongsTo
    {
        return $this->belongsTo(RadiusSyncOutbox::class, 'outbox_id');
    }
}

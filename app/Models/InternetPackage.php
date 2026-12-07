<?php

namespace App\Models;

use App\Enums\BillingCycle;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Configurable internet service package mapped to a FreeRADIUS group.
 */
class InternetPackage extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'store_id',
        'name',
        'slug',
        'radius_group_name',
        'rate_limit',
        'price',
        'billing_cycle',
        'billing_period_days',
        'session_timeout',
        'acct_interim_interval',
        'framed_pool',
        'is_active',
        'is_example',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'billing_cycle' => BillingCycle::class,
            'billing_period_days' => 'integer',
            'session_timeout' => 'integer',
            'acct_interim_interval' => 'integer',
            'is_active' => 'boolean',
            'is_example' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Build FreeRADIUS radgroupreply attributes derived from this package.
     *
     * @return array<int, array{attribute: string, op: string, value: string}>
     */
    public function toRadiusGroupReplyAttributes(): array
    {
        $attributes = [
            [
                'attribute' => 'Mikrotik-Rate-Limit',
                'op' => ':=',
                'value' => $this->rate_limit,
            ],
        ];

        $interimInterval = $this->acct_interim_interval ?? config('radius.default_interim_interval');
        if ($interimInterval) {
            $attributes[] = [
                'attribute' => 'Acct-Interim-Interval',
                'op' => ':=',
                'value' => (string) $interimInterval,
            ];
        }

        if ($this->session_timeout) {
            $attributes[] = [
                'attribute' => 'Session-Timeout',
                'op' => ':=',
                'value' => (string) $this->session_timeout,
            ];
        }

        if ($this->framed_pool) {
            $attributes[] = [
                'attribute' => 'Framed-Pool',
                'op' => ':=',
                'value' => $this->framed_pool,
            ];
        }

        return $attributes;
    }
}

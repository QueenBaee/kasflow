<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Encrypted PPPoE/RADIUS service credentials stored separately from app login passwords.
 */
class RadiusCredential extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'store_id',
        'customer_id',
        'username',
        'password_encrypted',
        'active_group',
        'auth_type',
        'is_rejected',
        'expiration_at',
        'reply_attributes',
    ];

    protected $hidden = [
        'password_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'password_encrypted' => 'encrypted',
            'is_rejected' => 'boolean',
            'expiration_at' => 'datetime',
            'reply_attributes' => 'array',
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

    public function setPlainPassword(string $plainPassword): void
    {
        $this->password_encrypted = $plainPassword;
    }

    public function getDecryptedPassword(): string
    {
        return (string) $this->password_encrypted;
    }
}

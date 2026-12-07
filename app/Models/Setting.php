<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * Global application key-value setting with per-key encryption support.
 */
class Setting extends Model
{
    protected $fillable = [
        'group',
        'key',
        'value',
        'is_encrypted',
        'updated_by_user_id',
    ];

    protected $hidden = [
        'value',
    ];

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function setPlainValue(?string $value, bool $encrypt = false): void
    {
        $this->is_encrypted = $encrypt;
        $this->value = ($encrypt && $value !== null && $value !== '')
            ? Crypt::encryptString($value)
            : $value;
    }

    public function getDecryptedValue(): ?string
    {
        if ($this->value === null || $this->value === '') {
            return $this->value;
        }

        return $this->is_encrypted
            ? Crypt::decryptString($this->value)
            : $this->value;
    }
}

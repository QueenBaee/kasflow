<?php

namespace App\Http\Requests;

use App\Models\Setting;
use Illuminate\Foundation\Http\FormRequest;

class TestRadiusConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('testConnection', Setting::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'db_host' => ['required', 'string', 'max:255'],
            'db_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'db_database' => ['required', 'string', 'max:128'],
            'db_username' => ['required', 'string', 'max:128'],
            'db_password' => ['nullable', 'string', 'max:255'],
            'coa_enabled' => ['required', 'boolean'],
            'coa_host' => ['required', 'string', 'max:255'],
            'coa_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'coa_secret' => ['nullable', 'string', 'max:255'],
        ];
    }
}

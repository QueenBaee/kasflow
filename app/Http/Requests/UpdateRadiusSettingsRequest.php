<?php

namespace App\Http\Requests;

use App\Models\Setting;
use App\Services\RadiusSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRadiusSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', Setting::class) ?? false;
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
            'coa_secret' => [
                Rule::requiredIf(fn () => $this->boolean('coa_enabled') && ! app(RadiusSettingsService::class)->hasEffectiveCoaSecret()),
                'nullable',
                'string',
                'max:255',
            ],
            'service_type' => ['required', Rule::in(['pppoe', 'hotspot'])],
            'isolation_mode' => ['required', Rule::in(['reject', 'group'])],
            'grace_period_days' => ['required', 'integer', 'min:0'],
            'retention_days' => ['required', 'integer', 'min:0'],
        ];
    }
}

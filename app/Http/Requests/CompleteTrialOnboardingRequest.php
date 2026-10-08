<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompleteTrialOnboardingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isTenantAdmin() === true && $this->user()->tenant_id !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('organization_name'))) {
            $this->merge(['organization_name' => trim($this->input('organization_name'))]);
        }
    }

    public function rules(): array
    {
        return [
            'organization_name' => [
                'required',
                'string',
                'max:120',
                'not_regex:/^\s*$/',
                static fn (string $attribute, mixed $value, \Closure $fail) => strip_tags((string) $value) !== $value
                    ? $fail('Nama organisasi harus berupa teks biasa.')
                    : null,
            ],
            'tenant_id' => ['prohibited'],
            'slug' => ['prohibited'],
            'status' => ['prohibited'],
            'role' => ['prohibited'],
            'package_id' => ['prohibited'],
            'subscription_id' => ['prohibited'],
            'duration' => ['prohibited'],
            'features' => ['prohibited'],
            'onboarding_completed_at' => ['prohibited'],
        ];
    }
}

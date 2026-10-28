<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class CancelAwarenessProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isTenantAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cancellation_reason' => ['required', 'string', 'max:1000'],
            'tenant_id' => ['prohibited'], 'status' => ['prohibited'],
            'cancelled_by' => ['prohibited'], 'cancelled_at' => ['prohibited'],
        ];
    }
}

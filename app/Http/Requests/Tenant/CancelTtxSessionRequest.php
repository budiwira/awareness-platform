<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class CancelTtxSessionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('cancellation_reason'))) {
            $this->merge(['cancellation_reason' => trim($this->input('cancellation_reason'))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cancellation_reason' => ['required', 'string', 'min:1', 'max:2000'],
            'status' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'cancelled_by' => ['prohibited'],
            'cancelled_at' => ['prohibited'],
            'created_by' => ['prohibited'],
            'inject_status' => ['prohibited'],
            'response_status' => ['prohibited'],
        ];
    }
}

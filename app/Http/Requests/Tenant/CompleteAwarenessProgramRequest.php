<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class CompleteAwarenessProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isTenantAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['prohibited'],
            'completed_by' => ['prohibited'],
            'completed_at' => ['prohibited'],
        ];
    }
}

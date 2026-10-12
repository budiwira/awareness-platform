<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class RemoveTtxSessionFacilitatorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tenant_id' => ['prohibited'],
            'assigned_by' => ['prohibited'],
            'session_id' => ['prohibited'],
            'role' => ['prohibited'],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
        ];
    }
}

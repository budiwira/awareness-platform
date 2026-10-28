<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class ScheduleAwarenessProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isTenantAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tenant_id' => ['prohibited'], 'course_version_id' => ['prohibited'],
            'status' => ['prohibited'], 'scheduled_by' => ['prohibited'], 'scheduled_at' => ['prohibited'],
        ];
    }
}

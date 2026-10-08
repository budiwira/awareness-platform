<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class CancelCourseAssignmentRequest extends FormRequest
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
            'status' => ['prohibited'],
            'cancelled_at' => ['prohibited'],
            'cancelled_by' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'learner_id' => ['prohibited'],
            'course_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
        ];
    }
}

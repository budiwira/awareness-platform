<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class StoreCourseAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isTenantAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'learner_id' => ['required', 'integer'],
            'course_id' => ['required', 'integer'],
            'tenant_id' => ['prohibited'],
            'assigned_by' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'status' => ['prohibited'],
            'assigned_at' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Tenant;

use App\Enums\AwarenessProgramCompletionPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAwarenessProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isTenantAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'target_type' => ['required', 'in:all_learners,organizational_units'],
            'completion_policy' => ['sometimes', Rule::enum(AwarenessProgramCompletionPolicy::class)],
            'organizational_unit_ids' => ['present', 'array', 'required_if:target_type,organizational_units'],
            'organizational_unit_ids.*' => ['integer', 'distinct'],
            'course_ids' => ['present', 'array'],
            'course_ids.*' => ['integer', 'distinct'],
            'start_at' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date', 'after:start_at'],
            'tenant_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'learner_ids' => ['prohibited'],
            'status' => ['prohibited'],
            'created_by' => ['prohibited'],
            'scheduled_by' => ['prohibited'],
            'activated_at' => ['prohibited'],
            'completed_by' => ['prohibited'],
            'cancelled_by' => ['prohibited'],
            'timestamps' => ['prohibited'],
        ];
    }
}

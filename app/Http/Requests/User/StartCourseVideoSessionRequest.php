<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class StartCourseVideoSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isUser();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tenant_id' => ['prohibited'],
            'learner_id' => ['prohibited'],
            'course_assignment_id' => ['prohibited'],
            'learning_item_id' => ['prohibited'],
            'covered_duration_ms' => ['prohibited'],
            'coverage_percent' => ['prohibited'],
            'complete' => ['prohibited'],
            'completed' => ['prohibited'],
            'completed_at' => ['prohibited'],
            'percent' => ['prohibited'],
            'watched' => ['prohibited'],
            'watched_ranges' => ['prohibited'],
            'completion_method' => ['prohibited'],
            'duration_seconds' => ['prohibited'],
        ];
    }
}

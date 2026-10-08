<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCourseVideoEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->isUser();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'session_id' => ['required', 'uuid'],
            'sequence' => ['required', 'integer', 'min:1'],
            'from_seconds' => ['required', 'numeric', 'min:0'],
            'to_seconds' => ['required', 'numeric', 'min:0'],
            'client_elapsed_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'player_state' => ['required', Rule::in(['playing', 'paused', 'seeking', 'ended', 'hidden'])],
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

<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class SubmitCourseCaseStudyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decisions' => ['required', 'array', 'min:1'],
            'decisions.*.scene_id' => ['required', 'integer', 'distinct'],
            'decisions.*.selected_option_id' => ['required', 'integer'],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'course_assignment_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'learning_item_id' => ['prohibited'],
            'score' => ['prohibited'],
            'quality' => ['prohibited'],
            'feedback' => ['prohibited'],
            'completed_at' => ['prohibited'],
            'submitted_at' => ['prohibited'],
        ];
    }
}

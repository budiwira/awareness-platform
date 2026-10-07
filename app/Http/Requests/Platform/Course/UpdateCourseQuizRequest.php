<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateCourseQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        $course = $this->route('course');

        return $course instanceof Course && Gate::allows('update', $course);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'estimated_duration_seconds' => ['nullable', 'integer', 'min:1'],
            'purpose' => ['required', Rule::in(['pretest', 'knowledge_check', 'module_quiz', 'posttest'])],
            'base_attempt_limit' => ['required', 'integer', 'between:1,100'],
            'quiz_title' => ['required', 'string', 'max:255'],
            'passing_score' => ['required', 'integer', 'between:0,100'],
            'duration_minutes' => ['nullable', 'integer', 'min:1'],
            'learner_instructions' => ['nullable', 'string', 'max:5000'],
            'type' => ['prohibited'],
            'course_module_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'training_module_id' => ['prohibited'],
            'quiz_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }
}

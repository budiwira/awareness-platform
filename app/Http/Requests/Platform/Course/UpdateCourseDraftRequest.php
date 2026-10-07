<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateCourseDraftRequest extends FormRequest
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
            'version_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'learning_objectives' => ['sometimes', 'array', 'max:100'],
            'learning_objectives.*' => ['required', 'string', 'max:1000'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:1'],
            'course_id' => ['prohibited'],
            'version_number' => ['prohibited'],
            'state' => ['prohibited'],
            'based_on_version_id' => ['prohibited'],
            'created_by' => ['prohibited'],
            'published_by' => ['prohibited'],
            'published_at' => ['prohibited'],
            'current_draft_version_id' => ['prohibited'],
            'current_published_version_id' => ['prohibited'],
        ];
    }
}

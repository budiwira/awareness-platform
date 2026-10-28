<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateCourseAwarenessRequest extends FormRequest
{
    public function authorize(): bool
    {
        $course = $this->route('course');

        return $course instanceof Course && Gate::allows('update', $course);
    }

    public function rules(): array
    {
        return [
            'version_id' => ['required', 'integer', 'min:1'],
            'topic_ids' => ['required', 'array'],
            'topic_ids.*' => ['integer', 'distinct', 'min:1'],
            'audience_ids' => ['required', 'array'],
            'audience_ids.*' => ['integer', 'distinct', 'min:1'],
        ];
    }
}

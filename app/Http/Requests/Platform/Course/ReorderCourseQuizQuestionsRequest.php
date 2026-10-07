<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReorderCourseQuizQuestionsRequest extends FormRequest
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
            'question_ids' => ['required', 'array', 'distinct'],
            'question_ids.*' => ['required', 'integer', 'min:1'],
        ];
    }
}

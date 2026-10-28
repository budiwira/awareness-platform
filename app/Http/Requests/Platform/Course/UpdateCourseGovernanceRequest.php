<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateCourseGovernanceRequest extends FormRequest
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
            'content_owner_id' => ['nullable', 'integer', 'min:1'],
            'last_reviewed_on' => ['nullable', 'date_format:Y-m-d'],
            'review_due_on' => ['nullable', 'date_format:Y-m-d'],
            'references' => ['present', 'array', 'max:20'],
            'references.*.label' => ['required', 'string', 'max:500'],
            'references.*.url' => ['nullable', 'string', 'max:2048'],
        ];
    }
}

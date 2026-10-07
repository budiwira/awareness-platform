<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class PublishCourseRequest extends FormRequest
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
            'state' => ['prohibited'],
            'published_by' => ['prohibited'],
            'published_at' => ['prohibited'],
            'current_draft_version_id' => ['prohibited'],
            'current_published_version_id' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UploadCourseMediaRequest extends FormRequest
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
            'kind' => ['required', 'string', Rule::in(['image', 'video', 'poster', 'caption'])],
            'file' => ['required', 'file', 'max:512000'],
            'course_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'storage_disk' => ['prohibited'],
            'storage_key' => ['prohibited'],
            'mime_type' => ['prohibited'],
            'byte_size' => ['prohibited'],
            'sha256' => ['prohibited'],
            'created_by' => ['prohibited'],
        ];
    }
}

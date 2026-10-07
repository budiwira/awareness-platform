<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ManagePackageCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $course = $this->route('course');

        return $course instanceof Course && Gate::allows('manageEntitlements', $course);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'course_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'package_id' => ['prohibited'],
            'created_by' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateCourseCaseStudyQualitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('course') instanceof Course && Gate::allows('update', $this->route('course'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'qualities' => ['required', 'array', 'between:2,4'],
            'qualities.*' => ['required', Rule::in(['best', 'acceptable', 'poor'])],
        ];
    }
}

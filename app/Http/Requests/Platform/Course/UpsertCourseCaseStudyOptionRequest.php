<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpsertCourseCaseStudyOptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('course') instanceof Course && Gate::allows('update', $this->route('course'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'option_text' => ['required', 'string', 'max:255'],
            'quality' => ['required', Rule::in(['best', 'acceptable', 'poor'])],
            'feedback' => ['required', 'string', 'max:1000'],
            'scene_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReorderCourseCaseStudyChildrenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('course') instanceof Course && Gate::allows('update', $this->route('course'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scene_ids' => [Rule::requiredIf(fn (): bool => $this->route('scene') === null), 'array'],
            'scene_ids.*' => ['integer', 'min:1', 'distinct'],
            'option_ids' => [Rule::requiredIf(fn (): bool => $this->route('scene') !== null), 'array', 'between:2,4'],
            'option_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }
}

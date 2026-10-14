<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreCourseCaseStudySceneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('course') instanceof Course && Gate::allows('update', $this->route('course'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'situation' => ['required', 'string', 'max:5000'],
            'options' => ['required', 'array', 'between:2,4'],
            'options.*.option_text' => ['required', 'string', 'max:255'],
            'options.*.quality' => ['required', Rule::in(['best', 'acceptable', 'poor'])],
            'options.*.feedback' => ['required', 'string', 'max:1000'],
            'learning_item_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }
}

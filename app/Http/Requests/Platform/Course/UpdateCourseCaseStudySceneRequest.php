<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateCourseCaseStudySceneRequest extends FormRequest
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
            'learning_item_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }
}

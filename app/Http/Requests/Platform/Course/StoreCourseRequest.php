<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Course::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['prohibited'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'learning_objectives' => ['sometimes', 'array', 'max:100'],
            'learning_objectives.*' => ['required', 'string', 'max:1000'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:1'],
            'created_by' => ['prohibited'],
            'version_number' => ['prohibited'],
            'state' => ['prohibited'],
            'based_on_version_id' => ['prohibited'],
            'published_by' => ['prohibited'],
            'published_at' => ['prohibited'],
            'current_draft_version_id' => ['prohibited'],
            'current_published_version_id' => ['prohibited'],
            'retired_at' => ['prohibited'],
        ];
    }
}

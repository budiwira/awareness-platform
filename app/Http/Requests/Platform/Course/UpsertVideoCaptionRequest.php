<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpsertVideoCaptionRequest extends FormRequest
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
            'language_code' => ['required', 'string', 'max:35', 'regex:/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'label' => ['required', 'string', 'max:100'],
            'media_asset_id' => ['required', 'integer', 'min:1'],
            'is_default' => ['required', 'boolean'],
            'source_type' => ['prohibited'],
            'provider_track_id' => ['prohibited'],
            'video_learning_item_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
        ];
    }
}

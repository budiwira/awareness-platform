<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateVideoItemRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'estimated_duration_seconds' => ['nullable', 'integer', 'min:1'],
            'source_type' => ['required', Rule::in(['private', 'youtube', 'vimeo'])],
            'media_asset_id' => ['nullable', 'integer', 'min:1', 'required_if:source_type,private'],
            'external_video_id' => ['nullable', 'string', 'max:64', 'required_if:source_type,youtube,vimeo'],
            'duration_seconds' => ['required', 'integer', 'min:1'],
            'poster_media_asset_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['prohibited'],
            'course_module_id' => ['prohibited'],
            'position' => ['prohibited'],
            'url' => ['prohibited'],
            'embed_html' => ['prohibited'],
            'storage_key' => ['prohibited'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $source = $this->input('source_type');
            $externalId = trim((string) $this->input('external_video_id', ''));
            if ($source === 'youtube' && preg_match('/^[A-Za-z0-9_-]{6,64}$/', $externalId) !== 1) {
                $validator->errors()->add('external_video_id', 'ID video YouTube tidak valid.');
            }
            if ($source === 'vimeo' && preg_match('/^[0-9]{1,20}$/', $externalId) !== 1) {
                $validator->errors()->add('external_video_id', 'ID video Vimeo tidak valid.');
            }
            if ($source !== 'private' && $this->filled('media_asset_id')) {
                $validator->errors()->add('media_asset_id', 'Aset privat hanya berlaku untuk sumber private.');
            }
            if ($source === 'private' && $this->filled('external_video_id')) {
                $validator->errors()->add('external_video_id', 'Video privat tidak menerima ID provider.');
            }
        });
    }
}

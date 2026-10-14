<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreLearningItemRequest extends FormRequest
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
            'type' => ['required', Rule::in(['article', 'video', 'quiz', 'case_study'])],
            'title' => ['required', 'string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'estimated_duration_seconds' => ['nullable', 'required_if:type,case_study', 'integer', 'min:1'],
            'content_html' => ['required_if:type,article', 'prohibited_unless:type,article', 'string'],

            'source_type' => ['required_if:type,video', 'prohibited_unless:type,video', Rule::in(['private', 'youtube', 'vimeo'])],
            'media_asset_id' => ['nullable', 'prohibited_unless:type,video', 'integer', 'min:1', 'required_if:source_type,private'],
            'external_video_id' => ['nullable', 'prohibited_unless:type,video', 'string', 'max:64', 'required_if:source_type,youtube,vimeo'],
            'duration_seconds' => ['required_if:type,video', 'prohibited_unless:type,video', 'integer', 'min:1'],
            'poster_media_asset_id' => ['nullable', 'prohibited_unless:type,video', 'integer', 'min:1'],
            'url' => ['prohibited'],
            'embed_html' => ['prohibited'],
            'storage_key' => ['prohibited'],

            'purpose' => ['required_if:type,quiz', 'prohibited_unless:type,quiz', Rule::in(['pretest', 'knowledge_check', 'module_quiz', 'posttest'])],
            'base_attempt_limit' => ['required_if:type,quiz', 'prohibited_unless:type,quiz', 'integer', 'between:1,100'],
            'quiz_title' => ['prohibited'],
            'passing_score' => ['required_if:type,quiz', 'prohibited_unless:type,quiz', 'integer', 'between:0,100'],
            'duration_minutes' => ['nullable', 'prohibited_unless:type,quiz', 'integer', 'min:1'],
            'learner_instructions' => ['nullable', 'prohibited_unless:type,quiz', 'string', 'max:5000'],

            'instructions' => ['nullable', 'prohibited_unless:type,case_study', 'string', 'max:10000', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && trim((string) $value) === '') {
                    $fail('Instruksi harus null atau berisi teks.');
                }
            }],
            'scenes' => ['sometimes', 'prohibited_unless:type,case_study', 'array', 'min:1'],
            'scenes.*.situation' => ['required_with:scenes', 'string', 'max:5000'],
            'scenes.*.options' => ['required_with:scenes', 'array', 'between:2,4'],
            'scenes.*.options.*.option_text' => ['required', 'string', 'max:255'],
            'scenes.*.options.*.quality' => ['required', Rule::in(['best', 'acceptable', 'poor'])],
            'scenes.*.options.*.feedback' => ['required', 'string', 'max:1000'],

            'course_module_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'training_module_id' => ['prohibited'],
            'quiz_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('source_type') === 'youtube' && is_string($this->input('external_video_id'))) {
            $this->merge(['external_video_id' => trim($this->input('external_video_id'))]);
        }
        if ($this->input('source_type') === 'vimeo' && is_string($this->input('external_video_id'))) {
            $this->merge(['external_video_id' => trim($this->input('external_video_id'))]);
        }
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->input('type') !== 'video') {
                return;
            }

            $source = $this->input('source_type');
            $externalId = (string) $this->input('external_video_id', '');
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

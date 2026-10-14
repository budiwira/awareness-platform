<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateCourseCaseStudyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('course') instanceof Course && Gate::allows('update', $this->route('course'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'estimated_duration_seconds' => ['required', 'integer', 'min:1'],
            'instructions' => ['nullable', 'string', 'max:10000', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && trim((string) $value) === '') {
                    $fail('Instruksi harus null atau berisi teks.');
                }
            }],
            'tenant_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class RetireCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $course = $this->route('course');

        return $course instanceof Course && Gate::allows('retire', $course);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:1', 'max:1000'],
            'course_id' => ['prohibited'],
            'retired_at' => ['prohibited'],
            'retired_by' => ['prohibited'],
            'retirement_reason' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan retirement wajib diisi.',
            'reason.string' => 'Alasan retirement harus berupa teks.',
            'reason.min' => 'Alasan retirement wajib diisi.',
            'reason.max' => 'Alasan retirement maksimal 1.000 karakter.',
        ];
    }
}

<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreCourseQuizQuestionRequest extends FormRequest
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
            'question' => ['required', 'string', 'max:1000'],
            'options' => ['required', 'array', 'min:2', 'max:6'],
            'options.*' => ['required', 'string', 'max:255'],
            'correct_index' => ['required', 'integer', 'min:0'],
            'explanation' => ['nullable', 'string', 'max:5000'],
            'quiz_id' => ['prohibited'],
            'position' => ['prohibited'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $options = $this->input('options');
            $correctIndex = $this->input('correct_index');
            if (is_array($options) && is_numeric($correctIndex) && (int) $correctIndex >= count($options)) {
                $validator->errors()->add('correct_index', 'Kunci jawaban melebihi jumlah pilihan.');
            }
        });
    }
}

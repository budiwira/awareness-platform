<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class SubmitCourseQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'answers' => ['required', 'array'],
            'answers.*' => ['nullable', 'integer', 'min:0'],
            'attempt_number' => ['prohibited'],
            'remaining_attempts' => ['prohibited'],
            'attempt_limit' => ['prohibited'],
            'score' => ['prohibited'],
            'passed' => ['prohibited'],
            'correct' => ['prohibited'],
            'points_awarded' => ['prohibited'],
            'original_correct_index' => ['prohibited'],
        ];
    }
}

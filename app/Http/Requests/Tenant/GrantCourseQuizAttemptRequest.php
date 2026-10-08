<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class GrantCourseQuizAttemptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
            'quantity' => ['prohibited'],
            'learner_id' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'quiz_id' => ['prohibited'],
            'attempt_limit' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}

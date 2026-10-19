<?php

namespace App\Http\Requests\Platform;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CtfAuthoringRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User && $actor->is_active && $actor->isSuperAdmin();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['required', Rule::in(['general', 'phishing', 'password', 'social_engineering', 'web'])],
            'difficulty' => ['required', Rule::in(['beginner', 'intermediate', 'advanced'])],
            'points' => ['required', 'integer', 'min:10', 'max:1000'],
            'flag' => ['nullable', 'string', 'min:4', 'max:255'],
            'hint' => ['prohibited'],
            'hints' => ['sometimes', 'array', 'max:3'],
            'hints.*' => ['array:position,title,body_html,unlock_after_incorrect_attempts'],
            'hints.*.position' => ['required', 'integer', 'between:1,3', 'distinct:strict'],
            'hints.*.title' => ['nullable', 'string', 'max:255'],
            'hints.*.body_html' => ['required', 'string', 'max:20000'],
            'hints.*.unlock_after_incorrect_attempts' => ['required', 'integer', 'min:0'],
            'review' => ['sometimes', 'nullable', 'array:solution_explanation_html,security_concept_html,common_mistakes_html,remediation_html'],
            'review.solution_explanation_html' => ['nullable', 'string', 'max:20000'],
            'review.security_concept_html' => ['nullable', 'string', 'max:20000'],
            'review.common_mistakes_html' => ['nullable', 'string', 'max:20000'],
            'review.remediation_html' => ['nullable', 'string', 'max:20000'],
            'status' => ['prohibited'],
            'state' => ['prohibited'],
            'version_number' => ['prohibited'],
            'review_required' => ['prohibited'],
            'challenge_version_id' => ['prohibited'],
            'challenge_id' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'hints.max' => 'Maksimal tiga hint dapat disimpan.',
            'hints.*.position.distinct' => 'Setiap hint harus memiliki posisi yang unik.',
            'hints.*.body_html.required' => 'Isi hint wajib diisi.',
            'hints.*.unlock_after_incorrect_attempts.min' => 'Ambang attempt tidak boleh negatif.',
        ];
    }
}

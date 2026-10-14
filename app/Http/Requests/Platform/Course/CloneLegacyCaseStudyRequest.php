<?php

namespace App\Http\Requests\Platform\Course;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class CloneLegacyCaseStudyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('course') instanceof Course && Gate::allows('update', $this->route('course'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'source_case_study_id' => ['required', 'integer', 'min:1', 'exists:case_studies,id'],
            'tenant_id' => ['prohibited'],
            'course_version_id' => ['prohibited'],
            'learning_item_id' => ['prohibited'],
            'imported_by' => ['prohibited'],
            'source_checksum' => ['prohibited'],
        ];
    }
}

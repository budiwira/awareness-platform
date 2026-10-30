<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Validation\Rule;

class CourseReportExportRequest extends CourseReportRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('report_type')) {
            $this->merge(['report_type' => 'needs_attention']);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'report_type' => ['required', Rule::in(['needs_attention', 'course_learning', 'legacy_history'])],
        ];
    }

    public function reportType(): string
    {
        return (string) $this->validated('report_type');
    }
}

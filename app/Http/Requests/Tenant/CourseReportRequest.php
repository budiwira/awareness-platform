<?php

namespace App\Http\Requests\Tenant;

use App\Enums\AwarenessProgramStatus;
use App\Enums\CourseAssignmentStatus;
use App\Enums\CourseTargetedRemediationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CourseReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->isTenantAdmin() && $user->is_active && $user->tenant_id !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'course' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::enum(CourseAssignmentStatus::class)],
            'view' => ['nullable', Rule::in(['overview', 'course', 'program', 'organization', 'topic', 'path', 'remediation', 'needs_attention'])],
            'program' => ['nullable', 'integer', 'min:1'],
            'program_status' => ['nullable', Rule::enum(AwarenessProgramStatus::class)],
            'organization_mode' => ['nullable', Rule::in(['historical', 'current'])],
            'unit' => ['nullable', 'integer', 'min:1'],
            'topic' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'path' => ['nullable', 'integer', 'min:1'],
            'remediation_status' => ['nullable', Rule::enum(CourseTargetedRemediationStatus::class)],
            'attention_remediation_state' => ['nullable', Rule::in(['none', 'active', 'completed', 'cancelled'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['from', 'to'])) {
                    return;
                }

                if ($this->input('view', 'overview') === 'organization'
                    && $this->input('organization_mode', 'historical') === 'historical'
                    && $this->filled('unit')
                    && ! $this->filled('program')) {
                    $validator->errors()->add('program', 'Program wajib dipilih untuk memfilter snapshot unit historis.');
                }

                $from = $this->input('from');
                $to = $this->input('to');
                if (! is_string($from) || ! is_string($to)) {
                    return;
                }

                $fromDate = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');
                $toDate = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'UTC');
                if ($fromDate->greaterThan($toDate)) {
                    $validator->errors()->add('from', 'Tanggal mulai tidak boleh setelah tanggal akhir.');

                    return;
                }

                if ($toDate->addDay()->greaterThan($fromDate->addMonthsNoOverflow(24))) {
                    $validator->errors()->add('to', 'Rentang laporan tidak boleh lebih dari 24 bulan.');
                }

            },
        ];
    }

    /** @return array{from: string|null, to: string|null, course: int|null, status: string|null, view: string, program: int|null, program_status: string|null, organization_mode: string, unit: int|null, topic: string|null, path: int|null, remediation_status: string|null, attention_remediation_state: string|null} */
    public function reportFilters(): array
    {
        $validated = $this->validated();

        return [
            'from' => isset($validated['from']) ? (string) $validated['from'] : null,
            'to' => isset($validated['to']) ? (string) $validated['to'] : null,
            'course' => isset($validated['course']) ? (int) $validated['course'] : null,
            'status' => isset($validated['status']) ? (string) $validated['status'] : null,
            'view' => isset($validated['view']) ? (string) $validated['view'] : 'overview',
            'program' => isset($validated['program']) ? (int) $validated['program'] : null,
            'program_status' => isset($validated['program_status']) ? (string) $validated['program_status'] : null,
            'organization_mode' => isset($validated['organization_mode']) ? (string) $validated['organization_mode'] : 'historical',
            'unit' => isset($validated['unit']) ? (int) $validated['unit'] : null,
            'topic' => isset($validated['topic']) ? (string) $validated['topic'] : null,
            'path' => isset($validated['path']) ? (int) $validated['path'] : null,
            'remediation_status' => isset($validated['remediation_status']) ? (string) $validated['remediation_status'] : null,
            'attention_remediation_state' => isset($validated['attention_remediation_state']) ? (string) $validated['attention_remediation_state'] : null,
        ];
    }
}

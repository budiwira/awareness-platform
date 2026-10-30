<?php

namespace App\Services\Reporting\Course;

use App\Services\Reporting\LearningEvidenceReconciliation;

final class CourseReportingReadModel
{
    public function __construct(
        private OrganizationOverviewReadModel $overview,
        private CoursePerformanceReadModel $performance,
        private ProgramPerformanceReadModel $programPerformance,
        private OrganizationalUnitReportReadModel $organizationalUnits,
        private TopicPerformanceReadModel $topicPerformance,
        private PathPerformanceReadModel $pathPerformance,
        private RemediationPerformanceReadModel $remediationPerformance,
        private NeedsAttentionReportReadModel $needsAttention,
        private LearningEvidenceReconciliation $learningEvidence,
    ) {}

    /**
     * @param  array{from: string|null, to: string|null, course: int|null, status: string|null, view: string, program: int|null, program_status: string|null, organization_mode: string, unit: int|null, topic: string|null, path: int|null, remediation_status: string|null, attention_remediation_state: string|null}  $filters
     * @return array<string, mixed>
     */
    public function forTenant(string $tenantId, array $filters): array
    {
        $range = CourseReportRange::make($filters['from'], $filters['to']);

        return [
            'as_of' => $range->asOf->toIso8601ZuluString(),
            'date_range' => $range->toArray(),
            'filters' => [
                'course' => $filters['course'],
                'status' => $filters['status'],
                'view' => $filters['view'],
                'program' => $filters['program'],
                'program_status' => $filters['program_status'],
                'organization_mode' => $filters['organization_mode'],
                'unit' => $filters['unit'],
                'topic' => $filters['topic'],
                'path' => $filters['path'],
                'remediation_status' => $filters['remediation_status'],
                'attention_remediation_state' => $filters['attention_remediation_state'],
            ],
            'overview' => $this->overview->forTenant($tenantId, $range),
            'trend' => $this->overview->activityTrend($tenantId, $range),
            'course_performance' => $this->performance->courses($tenantId, $range, $filters['course']),
            'drilldown' => $this->performance->drilldown($tenantId, $range, $filters['course'], $filters['status']),
            'program_performance' => $this->programPerformance->forTenant(
                $tenantId,
                $range,
                $filters['program'],
                $filters['program_status'],
            ),
            'organizational_units' => $this->organizationalUnits->forTenant(
                $tenantId,
                $range,
                $filters['organization_mode'],
                $filters['program'],
                $filters['unit'],
            ),
            'topic_performance' => $this->topicPerformance->forTenant($tenantId, $range, $filters['topic']),
            'path_performance' => $this->pathPerformance->forTenant($tenantId, $range, $filters['path']),
            'remediation_performance' => $this->remediationPerformance->forTenant(
                $tenantId,
                $range,
                $filters['remediation_status'],
            ),
            'needs_attention_report' => $this->needsAttention->forTenant(
                $tenantId,
                $filters['course'],
                $filters['unit'],
                $filters['attention_remediation_state'],
            ),
            'learning_evidence' => $this->learningEvidence->forTenant($tenantId),
        ];
    }
}

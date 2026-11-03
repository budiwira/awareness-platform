<?php

namespace App\Services\Reporting;

use App\Enums\CourseAssignmentStatus;
use App\Models\CourseAssignment;
use App\Models\ModuleAssignment;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\CourseLearningGainProjection;
use Illuminate\Support\Collection;

/**
 * @phpstan-type CourseRow array{id:int, source:string, learner:string, email:string, course:string, course_version:int|null, status:string, baseline_pretest_score:int|null, best_posttest_score:int|null, learning_gain:int|null, posttest_attempts_used:int, posttest_attempts_remaining:int, attempts_exhausted:bool, posttest_passed:bool, needs_attention:bool, assigned_at:string|null, completed_at:string|null}
 * @phpstan-type LegacyRow array{id:int, source:string, evidence_precision:string, learner:string, email:string, module:string, status:string, historical_score:int|null, historical_pretest_score:int|null, learning_gain:null, assigned_at:string|null, completed_at:string|null, cancelled_at:string|null}
 */
final class LearningEvidenceReconciliation
{
    public function __construct(private CourseLearningGainProjection $learningGain) {}

    /** @return array{course: array<string, mixed>, legacy: array<string, mixed>} */
    public function forTenant(string $tenantId): array
    {
        $courseRows = $this->courseRows(
            CourseAssignment::query()
                ->where('tenant_id', $tenantId)
                ->with(['learner:id,tenant_id,name,email', 'courseVersion:id,title,version_number'])
                ->orderByDesc('assigned_at')
                ->get(),
        );
        $legacyRows = $this->legacyRows(
            ModuleAssignment::query()
                ->where('tenant_id', $tenantId)
                ->with(['user:id,tenant_id,name,email', 'module:id,title'])
                ->orderByDesc('created_at')
                ->get(),
        );

        return [
            'course' => $this->courseSummary($courseRows),
            'legacy' => $this->legacySummary($legacyRows),
        ];
    }

    /** @return array{course: array<string, mixed>, legacy: array<string, mixed>} */
    public function forPlatform(): array
    {
        $courseRows = $this->courseRows(
            CourseAssignment::query()
                ->with(['learner:id,tenant_id,name,email', 'courseVersion:id,title,version_number'])
                ->get(),
        );
        $legacyRows = $this->legacyRows(
            ModuleAssignment::query()
                ->with(['user:id,tenant_id,name,email', 'module:id,title'])
                ->get(),
        );

        return [
            'course' => $this->courseSummary($courseRows),
            'legacy' => $this->legacySummary($legacyRows),
        ];
    }

    /** @return array{course: array{summary: array<string, mixed>, assignments: list<array<string, mixed>>}, legacy: array{summary: array<string, mixed>, assignments: list<array<string, mixed>>, attempts: list<array<string, mixed>>}} */
    public function forLearner(User $learner): array
    {
        abort_unless($learner->tenant_id !== null, 403);

        $courseRows = $this->courseRows(
            CourseAssignment::query()
                ->where('tenant_id', $learner->tenant_id)
                ->where('learner_id', $learner->id)
                ->with(['learner:id,tenant_id,name,email', 'courseVersion:id,title,version_number'])
                ->orderByDesc('assigned_at')
                ->get(),
        );
        $legacyRows = $this->legacyRows(
            ModuleAssignment::query()
                ->where('tenant_id', $learner->tenant_id)
                ->where('user_id', $learner->id)
                ->with(['user:id,tenant_id,name,email', 'module:id,title'])
                ->orderByDesc('created_at')
                ->get(),
        );
        $legacyAttempts = QuizAttempt::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('user_id', $learner->id)
            ->whereNull('course_assignment_id')
            ->with('quiz:id,title')
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (QuizAttempt $attempt): array => [
                'id' => $attempt->id,
                'source' => 'legacy_training',
                'quiz_title' => $attempt->quiz->title,
                'score' => $attempt->score,
                'passed' => $attempt->passed,
                'status' => $attempt->status,
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'review_allowed' => $attempt->status === 'submitted' && $attempt->passed === true,
            ])
            ->values()
            ->all();

        return [
            'course' => [
                'summary' => $this->courseSummary($courseRows),
                'assignments' => $courseRows,
            ],
            'legacy' => [
                'summary' => $this->legacySummary($legacyRows),
                'assignments' => $legacyRows,
                'attempts' => $legacyAttempts,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function courseExportRows(string $tenantId): array
    {
        return $this->courseRows(
            CourseAssignment::query()
                ->where('tenant_id', $tenantId)
                ->with(['learner:id,tenant_id,name,email', 'courseVersion:id,title,version_number'])
                ->orderBy('id')
                ->get(),
        );
    }

    /** @return list<array<string, mixed>> */
    public function legacyExportRows(string $tenantId): array
    {
        return $this->legacyRows(
            ModuleAssignment::query()
                ->where('tenant_id', $tenantId)
                ->with(['user:id,tenant_id,name,email', 'module:id,title'])
                ->orderBy('id')
                ->get(),
        );
    }

    /** @param Collection<int, CourseAssignment> $assignments
     * @return list<CourseRow>
     */
    private function courseRows(Collection $assignments): array
    {
        $metricsByAssignment = $this->learningGain->forAssignments($assignments);

        return $assignments->map(function (CourseAssignment $assignment) use ($metricsByAssignment): array {
            $metrics = $metricsByAssignment[$assignment->id];
            $version = $assignment->courseVersion;
            $learner = $assignment->learner;

            return [
                'id' => $assignment->id,
                'source' => 'canonical_course',
                'learner' => $learner->name,
                'email' => $learner->email,
                'course' => $version->title,
                'course_version' => $version->version_number,
                'status' => $assignment->status->value,
                'baseline_pretest_score' => $metrics['baseline_pretest_score'],
                'best_posttest_score' => $metrics['best_posttest_score'],
                'learning_gain' => $metrics['learning_gain'],
                'posttest_attempts_used' => $metrics['posttest_attempts_used'],
                'posttest_attempts_remaining' => $metrics['posttest_attempts_remaining'],
                'attempts_exhausted' => $metrics['attempts_exhausted'],
                'posttest_passed' => $metrics['posttest_passed'],
                'needs_attention' => $assignment->status === CourseAssignmentStatus::NeedsAttention,
                'assigned_at' => $assignment->assigned_at?->toIso8601String(),
                'completed_at' => $assignment->completed_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /** @param Collection<int, ModuleAssignment> $assignments
     * @return list<LegacyRow>
     */
    private function legacyRows(Collection $assignments): array
    {
        return $assignments->map(function (ModuleAssignment $assignment): array {
            $learner = $assignment->user;

            return [
                'id' => $assignment->id,
                'source' => 'legacy_training',
                'evidence_precision' => 'historical_result_only',
                'learner' => $learner->name,
                'email' => $learner->email,
                'module' => $assignment->module->title,
                'status' => $assignment->status,
                'historical_score' => $assignment->score,
                'historical_pretest_score' => $assignment->pretest_score,
                'learning_gain' => null,
                'assigned_at' => $assignment->created_at?->toIso8601String(),
                'completed_at' => $assignment->completed_at?->toIso8601String(),
                'cancelled_at' => $assignment->cancelled_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /** @param list<CourseRow> $rows
     * @return array<string, mixed>
     */
    private function courseSummary(array $rows): array
    {
        $rows = collect($rows);
        $assessed = $rows->whereNotNull('best_posttest_score');

        return [
            'source' => 'canonical_course',
            'total_assignments' => $rows->count(),
            'unique_learners' => $rows->pluck('email')->filter()->unique()->count(),
            'assigned' => $rows->where('status', CourseAssignmentStatus::Assigned->value)->count(),
            'in_progress' => $rows->where('status', CourseAssignmentStatus::InProgress->value)->count(),
            'needs_attention' => $rows->where('status', CourseAssignmentStatus::NeedsAttention->value)->count(),
            'completed' => $rows->where('status', CourseAssignmentStatus::Completed->value)->count(),
            'cancelled' => $rows->where('status', CourseAssignmentStatus::Cancelled->value)->count(),
            'average_pretest' => $this->averageNullable($rows->pluck('baseline_pretest_score')),
            'pretest_evidence_count' => $rows->whereNotNull('baseline_pretest_score')->count(),
            'average_best_posttest' => $this->averageNullable($rows->pluck('best_posttest_score')),
            'posttest_evidence_count' => $rows->whereNotNull('best_posttest_score')->count(),
            'average_learning_gain' => $this->averageNullable($rows->pluck('learning_gain')),
            'learning_gain_evidence_count' => $rows->whereNotNull('learning_gain')->count(),
            'posttest_attempts_used' => (int) $rows->sum('posttest_attempts_used'),
            'pass_rate' => $assessed->isEmpty()
                ? null
                : round(($assessed->where('posttest_passed', true)->count() / $assessed->count()) * 100, 1),
            'overdue' => null,
            'overdue_note' => 'Penugasan Course langsung tidak memiliki tenggat authoritative.',
        ];
    }

    /** @param list<LegacyRow> $rows
     * @return array<string, mixed>
     */
    private function legacySummary(array $rows): array
    {
        $rows = collect($rows);

        return [
            'source' => 'legacy_training',
            'total_assignments' => $rows->count(),
            'active_compatibility' => $rows->whereIn('status', ['assigned', 'in_progress'])->count(),
            'completed' => $rows->where('status', 'completed')->count(),
            'cancelled' => $rows->where('status', 'cancelled')->count(),
            'average_historical_score' => $this->averageNullable($rows->pluck('historical_score')),
            'historical_score_evidence_count' => $rows->whereNotNull('historical_score')->count(),
            'learning_gain' => null,
            'evidence_note' => 'Skor legacy adalah bukti historis dan bukan Learning Gain Course.',
        ];
    }

    /** @param iterable<int|null> $values */
    private function averageNullable(iterable $values): ?float
    {
        $values = collect($values)->filter(fn (?int $value): bool => $value !== null);

        return $values->isEmpty() ? null : round((float) $values->average(), 1);
    }
}

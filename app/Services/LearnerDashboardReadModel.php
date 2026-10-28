<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\CaseParticipation;
use App\Models\CourseAssignment;
use App\Models\CourseItemCompletion;
use App\Models\LearningPathAssignmentCourse;
use App\Models\ModuleAssignment;
use App\Models\PhishingTarget;
use App\Models\QuizAttempt;
use App\Models\TtxScore;
use App\Models\User;
use App\Support\Scoring\AwarenessScore;
use App\Support\Scoring\CtfAwarenessProjection;
use Carbon\CarbonImmutable;

class LearnerDashboardReadModel
{
    public function __construct(
        private readonly CourseLearnerReadModel $courses,
        private readonly AwarenessProgramLearnerReadModel $programs,
        private readonly LearningPathAssignmentReadModel $paths,
        private readonly CourseTargetedRemediationReadModel $additionalLearning,
        private readonly CtfAwarenessProjection $ctfAwareness,
        private readonly AwarenessScore $awarenessScore,
    ) {}

    /** @return array<string, mixed> */
    public function forLearner(User $learner): array
    {
        $this->authorize($learner);

        $courseIndex = $this->courses->assignments($learner);
        $programIndex = $this->programs->index($learner);
        $pathIndex = $this->paths->learnerIndex($learner);
        $additionalLearningIndex = $this->additionalLearning->learnerIndex($learner);
        $runtimeAvailable = $learner->tenant?->currentSubscription() !== null;

        $continueLearning = $this->continueLearning($learner, $courseIndex['current_learning'], $runtimeAvailable);
        $actionRequired = $this->actionRequired(
            $learner,
            $courseIndex['current_learning'],
            $additionalLearningIndex['active_remediations'],
            $runtimeAvailable,
        );

        return [
            'tenant_name' => $learner->tenant?->name,
            'continue_learning' => $continueLearning,
            'action_required' => $actionRequired,
            'learning_summary' => $this->learningSummary($learner, $programIndex, $pathIndex),
            'due_soon' => $this->dueSoon($programIndex['programs']),
            'recent_achievement' => $this->recentAchievement($courseIndex['completed_history']),
            'awareness_score' => $this->awarenessScore($learner),
            'empty_state' => $continueLearning === null ? [
                'title' => $actionRequired === [] ? 'Semua sudah tertangani' : 'Tidak ada Course yang dapat dilanjutkan',
                'message' => $actionRequired === []
                    ? 'Saat ini tidak ada pembelajaran aktif. Pembelajaran yang selesai tetap tersedia di Pembelajaran Saya.'
                    : 'Tinjau tindakan yang tersedia agar pembelajaran Anda dapat dilanjutkan.',
                'action_url' => route('user.courses.index'),
            ] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $currentLearning
     * @return array<string, mixed>|null
     */
    private function continueLearning(User $learner, array $currentLearning, bool $runtimeAvailable): ?array
    {
        $candidates = collect($currentLearning)
            ->whereIn('status', [CourseAssignmentStatus::InProgress->value, CourseAssignmentStatus::Assigned->value])
            ->sortBy(fn (array $assignment): int => $assignment['status'] === CourseAssignmentStatus::InProgress->value ? 0 : 1)
            ->values();

        if (! $runtimeAvailable) {
            $paused = $candidates->first();

            return $paused === null ? null : [
                'state' => 'paused',
                'title' => $paused['title'],
                'next_item' => null,
                'progress' => $paused['progress'],
                'status_label' => 'Dijeda',
                'message' => 'Progres Anda tersimpan. Akses belajar akan tersedia kembali setelah langganan organisasi aktif.',
                'action_label' => null,
                'action_url' => null,
                'contexts' => $this->assignmentContexts($learner, (int) $paused['id']),
                'saved_progress' => [
                    'completed_items' => CourseItemCompletion::query()
                        ->where('tenant_id', $learner->tenant_id)
                        ->where('course_assignment_id', $paused['id'])
                        ->count(),
                ],
            ];
        }

        foreach ($candidates as $candidate) {
            $assignment = $this->ownedAssignment($learner, (int) $candidate['id']);
            $runtime = $this->courses->course($learner, $assignment);
            if ($runtime['continue_learning'] === null) {
                continue;
            }

            return [
                'state' => 'available',
                'title' => $candidate['title'],
                'next_item' => $runtime['continue_learning']['title'],
                'progress' => $runtime['progress'],
                'status_label' => $candidate['status'] === CourseAssignmentStatus::InProgress->value
                    ? 'Sedang dipelajari'
                    : 'Siap dimulai',
                'message' => null,
                'action_label' => $candidate['status'] === CourseAssignmentStatus::InProgress->value
                    ? 'Lanjutkan belajar'
                    : 'Mulai belajar',
                'action_url' => route('user.courses.continue', $assignment),
                'contexts' => $this->assignmentContexts($learner, $assignment->id),
                'saved_progress' => null,
            ];
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $currentLearning
     * @param  list<array<string, mixed>>  $remediations
     * @return list<array<string, mixed>>
     */
    private function actionRequired(User $learner, array $currentLearning, array $remediations, bool $runtimeAvailable): array
    {
        $actions = collect();
        $attention = collect($currentLearning)->firstWhere('status', CourseAssignmentStatus::NeedsAttention->value);

        if ($attention !== null) {
            $itemTitle = null;
            if ($runtimeAvailable) {
                $assignment = $this->ownedAssignment($learner, (int) $attention['id']);
                $itemTitle = $this->courses->course($learner, $assignment)['continue_learning']['title'] ?? null;
            }

            $actions->push([
                'kind' => 'needs_attention',
                'label' => 'Perlu perhatian',
                'title' => $itemTitle ?? $attention['title'],
                'context' => $itemTitle === null ? null : $attention['title'],
                'message' => 'Course ini memerlukan tindakan sebelum dapat dilanjutkan. Progres Anda tetap tersimpan.',
                'action_label' => $runtimeAvailable ? 'Lihat tindakan diperlukan' : null,
                'action_url' => $runtimeAvailable ? route('user.courses.show', $attention['id']) : null,
            ]);
        }

        $remediation = collect($remediations)->first();
        if ($remediation !== null) {
            $canContinue = $runtimeAvailable && $remediation['display_state'] === 'available';
            $actions->push([
                'kind' => 'additional_learning',
                'label' => 'Additional Learning',
                'title' => $remediation['course_title'],
                'context' => null,
                'message' => $canContinue
                    ? 'Selesaikan pembelajaran ini sebelum kembali ke Course Anda.'
                    : 'Pembelajaran tambahan tersimpan dan belum dapat dibuka saat ini.',
                'action_label' => $canContinue ? str_replace('belajar', 'Additional Learning', $remediation['action_label']) : null,
                'action_url' => $canContinue ? $remediation['action_url'] : null,
            ]);
        }

        return $actions->take(2)->values()->all();
    }

    /**
     * @param  array<string, mixed>  $programIndex
     * @param  array<string, mixed>  $pathIndex
     * @return array<string, array<string, mixed>>
     */
    private function learningSummary(User $learner, array $programIndex, array $pathIndex): array
    {
        $courseQuery = CourseAssignment::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('status', [...CourseAssignmentStatus::openValues(), CourseAssignmentStatus::Completed->value]);
        $courseStatuses = $courseQuery->pluck('status');

        $programs = collect($programIndex['programs']);
        $activePrograms = $programs->whereIn('status', ['scheduled', 'active'])->count();
        $completedPrograms = $programs->where('status', 'completed')->count();
        $activePaths = count($pathIndex['active_paths']);
        $completedPaths = count($pathIndex['completed_paths']);

        return [
            'courses' => [
                'label' => 'Course',
                'total' => $courseStatuses->count(),
                'active' => $courseStatuses
                    ->filter(fn (mixed $status): bool => $status instanceof CourseAssignmentStatus
                        && in_array($status->value, CourseAssignmentStatus::openValues(), true))
                    ->count(),
                'completed' => $courseStatuses
                    ->filter(fn (mixed $status): bool => $status === CourseAssignmentStatus::Completed)
                    ->count(),
                'url' => route('user.courses.index'),
            ],
            'programs' => [
                'label' => 'Program',
                'total' => $programs->count(),
                'active' => $activePrograms,
                'completed' => $completedPrograms,
                'url' => route('user.programs.index'),
            ],
            'paths' => [
                'label' => 'Learning Path',
                'total' => $activePaths + $completedPaths,
                'active' => $activePaths,
                'completed' => $completedPaths,
                'url' => null,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $programs
     * @return list<array<string, mixed>>
     */
    private function dueSoon(array $programs): array
    {
        $now = CarbonImmutable::now();
        $cutoff = $now->addDays(30);

        return collect($programs)
            ->filter(function (array $program) use ($cutoff): bool {
                if ($program['due_at'] === null || $program['completed_course_count'] >= $program['course_count']) {
                    return false;
                }

                return CarbonImmutable::parse($program['due_at'])->lessThanOrEqualTo($cutoff);
            })
            ->sortBy('due_at')
            ->take(3)
            ->map(fn (array $program): array => [
                'title' => $program['name'],
                'due_at' => $program['due_at'],
                'is_overdue' => $program['is_overdue'],
                'completed_courses' => $program['completed_course_count'],
                'total_courses' => $program['course_count'],
                'action_url' => $program['detail_url'],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $completedHistory
     * @return array<string, mixed>|null
     */
    private function recentAchievement(array $completedHistory): ?array
    {
        $achievement = collect($completedHistory)->first(
            fn (array $assignment): bool => $assignment['completed_at'] !== null
        );

        if ($achievement === null) {
            return null;
        }

        return [
            'title' => $achievement['title'],
            'completed_at' => $achievement['completed_at'],
            'action_label' => $achievement['certificate_available'] ? 'Lihat sertifikat' : null,
            'action_url' => $achievement['certificate_available']
                ? route('user.courses.certificate', $achievement['id'])
                : null,
        ];
    }

    /** @return array{overall: int, action_url: string} */
    private function awarenessScore(User $learner): array
    {
        $tenantId = (string) $learner->tenant_id;
        $score = $this->awarenessScore->compute(
            ModuleAssignment::query()->where('tenant_id', $tenantId)->where('user_id', $learner->id)->get(),
            QuizAttempt::query()->where('tenant_id', $tenantId)->where('user_id', $learner->id)->whereNull('course_assignment_id')->get(),
            CaseParticipation::query()->where('tenant_id', $tenantId)->where('user_id', $learner->id)->get(),
            $this->ctfAwareness->contributionsForUser($tenantId, $learner->id),
            TtxScore::query()->where('tenant_id', $tenantId)->where('user_id', $learner->id)->get(),
            $this->ctfAwareness->eligibleWeight(),
            null,
            PhishingTarget::query()
                ->where('user_id', $learner->id)
                ->whereHas('campaign', fn ($query) => $query->where('tenant_id', $tenantId))
                ->get(),
        );

        return ['overall' => $score['overall'], 'action_url' => route('user.score')];
    }

    /** @return list<array{type: string, label: string}> */
    private function assignmentContexts(User $learner, int $assignmentId): array
    {
        $contexts = collect();
        $programResolution = AwarenessProgramAssignmentResolution::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->where('course_assignment_id', $assignmentId)
            ->with('participant.program')
            ->first();
        if ($programResolution?->participant?->program !== null) {
            $contexts->push(['type' => 'Program', 'label' => $programResolution->participant->program->name]);
        }

        $pathCourse = LearningPathAssignmentCourse::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->where('course_assignment_id', $assignmentId)
            ->with('pathAssignment')
            ->first();
        if ($pathCourse?->pathAssignment !== null) {
            $contexts->push(['type' => 'Learning Path', 'label' => $pathCourse->pathAssignment->path_name_snapshot]);
        }

        return $contexts->values()->all();
    }

    private function ownedAssignment(User $learner, int $assignmentId): CourseAssignment
    {
        return CourseAssignment::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->findOrFail($assignmentId);
    }

    private function authorize(User $learner): void
    {
        abort_unless(
            $learner->is_active
            && ! $learner->trashed()
            && $learner->isUser()
            && $learner->tenant_id !== null,
            403,
        );
    }
}

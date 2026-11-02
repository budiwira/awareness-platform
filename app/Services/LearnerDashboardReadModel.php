<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\CaseParticipation;
use App\Models\CourseAssignment;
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
        private readonly CourseQuizRuntimeService $quizRuntime,
        private readonly AwarenessProgramLearnerReadModel $programs,
        private readonly LearningPathAssignmentReadModel $paths,
        private readonly CourseTargetedRemediationReadModel $additionalLearning,
        private readonly CtfEventRuntimeService $ctfEvents,
        private readonly TtxSessionAccessService $tabletop,
        private readonly LegacyLearningCompatibility $legacy,
        private readonly TenantEntitlement $entitlement,
        private readonly UserAccessManager $userAccess,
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
        $remediationIndex = $this->additionalLearning->learnerIndex($learner);
        $runtimeAvailable = $learner->tenant?->currentSubscription() !== null;
        $ids = collect($courseIndex['current_learning'])->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $courseCandidates = $this->courseCandidates(
            $learner,
            $courseIndex['current_learning'],
            $this->courseMetadata($learner, $ids),
            $runtimeAvailable,
        );
        $security = $this->securityActivities($learner);
        $candidates = collect($courseCandidates)
            ->concat($this->securityCandidates($security))
            ->concat($this->legacyCandidates($learner));
        $selected = $candidates->sort(fn (array $a, array $b): int => $a['sort'] <=> $b['sort'])->first();
        $primary = $selected['projection'] ?? $this->emptyPrimaryAction();
        $outcomeSource = ($selected['kind'] ?? null) === 'course'
            ? $selected
            : collect($courseCandidates)->sort(fn (array $a, array $b): int => $a['sort'] <=> $b['sort'])->first();
        $outcome = $outcomeSource['learning_outcome']
            ?? $this->completedLearningOutcome($learner, $courseIndex['completed_history'], $runtimeAvailable);
        $actions = $this->compatibilityActions(
            $learner,
            $courseIndex['current_learning'],
            $remediationIndex['active_remediations'],
            $runtimeAvailable,
        );

        return [
            'tenant_name' => $learner->tenant?->name,
            'primary_action' => $primary,
            'learning_outcome' => $outcome,
            'needs_attention' => $this->needsAttention($courseCandidates),
            'security_activities' => $security,
            // Retained during 3A so the existing presentation remains compatible.
            'continue_learning' => $this->compatibilityContinue($primary),
            'action_required' => $actions,
            'learning_summary' => $this->learningSummary($learner, $programIndex, $pathIndex),
            'due_soon' => $this->dueSoon($programIndex['programs']),
            'recent_achievement' => $this->recentAchievement($courseIndex['completed_history']),
            'awareness_score' => $this->awarenessScore($learner),
            'empty_state' => $primary['state'] === 'empty' ? [
                'title' => $primary['title'],
                'message' => $primary['message'],
                'action_url' => null,
            ] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $summaries
     * @param  array<int, array{contexts: list<array{type: string, label: string}>, due_at: ?string}>  $metadata
     * @return list<array<string, mixed>>
     */
    private function courseCandidates(User $learner, array $summaries, array $metadata, bool $runtimeAvailable): array
    {
        $candidates = [];
        foreach ($summaries as $summary) {
            $assignment = $this->ownedAssignment($learner, (int) $summary['id']);
            $meta = $metadata[$assignment->id] ?? ['contexts' => [], 'due_at' => null];
            if (! $runtimeAvailable) {
                $candidates[] = $this->courseCandidate(
                    $assignment, $summary, null, null, $meta, 7, 'paused', 'Akses dijeda',
                    'Progres Anda tersimpan. Akses belajar tersedia kembali setelah langganan organisasi aktif.', null, null,
                );

                continue;
            }

            $runtime = $this->courses->course($learner, $assignment);
            $item = $this->currentItem($runtime);
            $quiz = $item !== null && $item['type'] === 'quiz'
                ? $this->quizRuntime->state($learner, $assignment, (int) $item['id'])
                : null;
            $recovery = $runtime['recovery'];
            if ($assignment->status === CourseAssignmentStatus::NeedsAttention) {
                $hasAction = is_array($recovery) && $recovery['action_url'] !== null;
                $candidates[] = $this->courseCandidate(
                    $assignment, $summary, $runtime, $quiz, $meta, $hasAction ? 1 : 7,
                    'needs_attention', 'Perlu perhatian',
                    $recovery['message'] ?? 'Course memerlukan tindakan sebelum dapat dilanjutkan. Progres Anda tetap tersimpan.',
                    $hasAction ? $recovery['action_label'] : null,
                    $hasAction ? $recovery['action_url'] : null,
                );

                continue;
            }
            if ($item === null) {
                continue;
            }

            $quizStatus = $quiz['status'] ?? null;
            $assessmentActionable = $quiz !== null && (
                in_array($quizStatus, ['in_progress', 'failed_retry_available'], true)
                || (($quiz['purpose'] ?? null) === CourseAssessmentPolicy::POSTTEST && $quizStatus === 'available')
            );
            $cooldown = $quizStatus === 'cooldown';
            $priority = $cooldown ? 7 : ($assessmentActionable ? 2 : ($assignment->status === CourseAssignmentStatus::InProgress ? 3 : 4));
            [$label, $url] = $this->courseAction($assignment, $item, $quiz, $cooldown);
            $candidates[] = $this->courseCandidate(
                $assignment, $summary, $runtime, $quiz, $meta, $priority,
                $cooldown ? 'cooldown' : 'actionable',
                $cooldown ? 'Masa tunggu Posttest' : ($assignment->status === CourseAssignmentStatus::Assigned ? 'Siap dimulai' : 'Sedang dipelajari'),
                $cooldown ? 'Posttest dapat dicoba kembali setelah masa tunggu berakhir.' : null,
                $label, $url,
            );
        }

        return $candidates;
    }

    /** @return array<string, mixed> */
    private function courseCandidate(
        CourseAssignment $assignment,
        array $summary,
        ?array $runtime,
        ?array $quiz,
        array $metadata,
        int $priority,
        string $state,
        string $status,
        ?string $message,
        ?string $actionLabel,
        ?string $actionUrl,
    ): array {
        $item = $runtime === null ? null : $this->currentItem($runtime);
        $context = collect($metadata['contexts'])->map(fn (array $value): string => $value['type'].' · '.$value['label'])->implode(' · ');

        return [
            'kind' => 'course',
            'assignment' => $assignment,
            'runtime' => $runtime,
            'sort' => $this->courseSort($priority, $metadata['due_at'], $assignment),
            'learning_outcome' => $this->learningOutcome($runtime['awareness_assessment'] ?? null),
            'projection' => [
                'kind' => 'course',
                'state' => $state,
                'title' => $summary['title'],
                'context_label' => $context !== '' ? $context : null,
                'status_label' => $status,
                'next_step_label' => $item['title'] ?? null,
                'progress' => $runtime['progress'] ?? $summary['progress'],
                'available_at' => $quiz['cooldown_until'] ?? null,
                'authoritative_due_at' => $metadata['due_at'],
                'action_label' => $actionLabel,
                'action_url' => $actionUrl,
                'message' => $message,
                'contexts' => $metadata['contexts'],
            ],
        ];
    }

    /** @return array{0: string, 1: string} */
    private function courseAction(CourseAssignment $assignment, array $item, ?array $quiz, bool $cooldown): array
    {
        $url = route('user.courses.items.show', [$assignment, $item['id']]);
        if ($cooldown) {
            return ['Lihat status assessment', $url];
        }
        if ($quiz !== null) {
            return [match (true) {
                $quiz['purpose'] === CourseAssessmentPolicy::PRETEST && $quiz['status'] === 'in_progress' => 'Lanjutkan Pretest',
                $quiz['purpose'] === CourseAssessmentPolicy::PRETEST => 'Mulai Pretest',
                $quiz['purpose'] === CourseAssessmentPolicy::POSTTEST && $quiz['status'] === 'in_progress' => 'Lanjutkan Posttest',
                $quiz['purpose'] === CourseAssessmentPolicy::POSTTEST && $quiz['status'] === 'failed_retry_available' => 'Coba lagi Posttest',
                $quiz['purpose'] === CourseAssessmentPolicy::POSTTEST => 'Mulai Posttest',
                $quiz['status'] === 'in_progress' => 'Lanjutkan assessment',
                default => 'Mulai assessment',
            }, $url];
        }

        return [match ($item['type']) {
            'video' => $assignment->status === CourseAssignmentStatus::Assigned ? 'Mulai belajar' : 'Lanjutkan video',
            'case_study' => $assignment->status === CourseAssignmentStatus::Assigned ? 'Mulai studi kasus' : 'Lanjutkan studi kasus',
            default => $assignment->status === CourseAssignmentStatus::Assigned ? 'Mulai belajar' : 'Lanjutkan belajar',
        }, $url];
    }

    /** @return array<string, mixed>|null */
    private function currentItem(array $runtime): ?array
    {
        $id = $runtime['continue_learning']['item_id'] ?? null;
        foreach ($runtime['modules'] as $module) {
            foreach ($module['items'] as $item) {
                if ($id !== null && (int) $item['id'] === (int) $id && $item['accessible'] === true) {
                    return $item;
                }
            }
        }

        return null;
    }

    /** @return array<int, int|string> */
    private function courseSort(int $priority, ?string $dueAt, CourseAssignment $assignment): array
    {
        return [
            $priority,
            $dueAt ?? '9999-12-31T23:59:59+00:00',
            $assignment->started_at?->toIso8601String() ?? '9999-12-31T23:59:59+00:00',
            $assignment->assigned_at?->toIso8601String() ?? '9999-12-31T23:59:59+00:00',
            $assignment->id,
        ];
    }

    /** @param list<array<string, mixed>> $candidates */
    private function needsAttention(array $candidates): array
    {
        $candidate = collect($candidates)
            ->filter(fn (array $value): bool => $value['assignment']->status === CourseAssignmentStatus::NeedsAttention)
            ->sort(fn (array $a, array $b): int => $a['sort'] <=> $b['sort'])->first();
        if ($candidate === null) {
            return ['visible' => false, 'reason_code' => null, 'status_label' => null, 'message' => null, 'recovery_action' => null];
        }
        $assessment = $candidate['runtime']['awareness_assessment'] ?? [];
        $recovery = $candidate['runtime']['recovery'] ?? null;

        return [
            'visible' => true,
            'reason_code' => ($assessment['attempts_exhausted'] ?? false) ? 'posttest_attempts_exhausted' : 'course_action_required',
            'status_label' => 'Perlu perhatian',
            'message' => $recovery['message'] ?? 'Course memerlukan tindakan sebelum dapat dilanjutkan. Progres Anda tetap tersimpan.',
            'recovery_action' => is_array($recovery) && $recovery['action_url'] !== null
                ? ['label' => $recovery['action_label'], 'url' => $recovery['action_url']]
                : null,
        ];
    }

    /** @return array{ctf: ?array<string, mixed>, tabletop: ?array<string, mixed>} */
    private function securityActivities(User $learner): array
    {
        $event = collect($this->ctfEvents->events($learner))
            ->reject(fn (array $value): bool => ($value['status'] ?? null) === 'cancelled')
            ->sortBy(fn (array $value): string => match ($value['status'] ?? null) {
                'active' => '0', 'scheduled' => '1', 'completed' => '2', default => '9',
            }.'|'.($value['starts_at'] ?? '9999').'|'.str_pad((string) ($value['id'] ?? 0), 20, '0', STR_PAD_LEFT))
            ->first();
        $ctf = $event === null ? null : [
            'kind' => 'ctf_event',
            'state' => match ($event['status']) {
                'active' => ($event['solved_count'] ?? 0) < ($event['challenge_count'] ?? 0) ? 'NEEDS_ACTION' : 'IN_PROGRESS',
                'scheduled' => 'AVAILABLE', default => 'COMPLETED',
            },
            'title' => $event['title'],
            'status_label' => match ($event['status']) {
                'active' => 'Event aktif', 'scheduled' => 'Terjadwal', default => 'Selesai'
            },
            'starts_at' => $event['starts_at'],
            'ends_at' => $event['ends_at'],
            'progress' => ['completed' => (int) $event['solved_count'], 'total' => (int) $event['challenge_count']],
            'action_label' => $event['status'] === 'completed' ? 'Lihat hasil Event' : 'Buka CTF Event',
            'action_url' => route('user.ctf.events.show', $event['id']),
        ];

        $session = $this->tabletop->discovery($learner)
            ->reject(fn (array $value): bool => $value['status'] === 'cancelled')
            ->sortBy(fn (array $value): string => match ($value['status']) {
                'in_progress' => '0', 'ready' => '1', 'paused' => '2', 'debrief' => '3', 'completed' => '4', default => '9',
            }.'|'.($value['scheduled_at'] ?? '9999').'|'.str_pad((string) $value['id'], 20, '0', STR_PAD_LEFT))
            ->first();
        $ttx = $session === null ? null : [
            'kind' => 'tabletop',
            'state' => match ($session['status']) {
                'ready' => 'AVAILABLE', 'in_progress', 'paused', 'debrief' => 'IN_PROGRESS', default => 'COMPLETED'
            },
            'title' => $session['title'],
            'status_label' => match ($session['status']) {
                'ready' => 'Siap dimulai', 'in_progress' => 'Sedang berlangsung', 'paused' => 'Dijeda',
                'debrief' => 'Menunggu review', default => 'Selesai',
            },
            'scheduled_at' => $session['scheduled_at'],
            'action_label' => match ($session['status']) {
                'ready' => 'Buka briefing', 'in_progress' => 'Lanjutkan Tabletop', 'completed' => 'Lihat hasil', default => 'Lihat status',
            },
            'action_url' => $session['status'] === 'completed'
                ? route('tenant.ttx.sessions.participant-result', $session['id'])
                : route('tenant.ttx.sessions.workspace', $session['id']),
        ];

        return ['ctf' => $ctf, 'tabletop' => $ttx];
    }

    /** @return list<array<string, mixed>> */
    private function securityCandidates(array $activities): array
    {
        $result = [];
        if (($ctf = $activities['ctf']) !== null && in_array($ctf['state'], ['NEEDS_ACTION', 'AVAILABLE'], true)) {
            $result[] = ['kind' => 'ctf_event', 'sort' => [5, $ctf['state'] === 'NEEDS_ACTION' ? 0 : 1, $ctf['starts_at'] ?? '9999', 0], 'projection' => $this->activityPrimary($ctf)];
        }
        if (($ttx = $activities['tabletop']) !== null && in_array($ttx['status_label'], ['Siap dimulai', 'Sedang berlangsung'], true)) {
            $result[] = ['kind' => 'tabletop', 'sort' => [5, $ttx['status_label'] === 'Sedang berlangsung' ? 0 : 1, $ttx['scheduled_at'] ?? '9999', 1], 'projection' => $this->activityPrimary($ttx)];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function activityPrimary(array $activity): array
    {
        return [
            'kind' => $activity['kind'], 'state' => 'actionable', 'title' => $activity['title'],
            'context_label' => $activity['kind'] === 'ctf_event' ? 'CTF Event' : 'Tabletop',
            'status_label' => $activity['status_label'], 'next_step_label' => null,
            'progress' => $activity['progress'] ?? null,
            'available_at' => $activity['starts_at'] ?? $activity['scheduled_at'] ?? null,
            'authoritative_due_at' => $activity['ends_at'] ?? null,
            'action_label' => $activity['action_label'], 'action_url' => $activity['action_url'],
            'message' => null, 'contexts' => [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function legacyCandidates(User $learner): array
    {
        if ($learner->tenant === null || $learner->tenant->currentSubscription() === null) {
            return [];
        }
        $query = ModuleAssignment::query()
            ->where('tenant_id', $learner->tenant_id)->where('user_id', $learner->id)
            ->whereIn('status', ['assigned', 'in_progress'])->with('module:id,title');
        $this->legacy->constrainToPreCutover($query);

        return $query->get()
            ->filter(fn (ModuleAssignment $value): bool => $value->module !== null
                && $this->entitlement->hasModule($learner->tenant, $value->training_module_id)
                && $this->userAccess->hasModuleAccessById($learner, $value->training_module_id))
            ->map(fn (ModuleAssignment $value): array => [
                'kind' => 'legacy',
                'sort' => [6, $value->status === 'in_progress' ? 0 : 1, $value->created_at?->toIso8601String() ?? '9999', $value->id],
                'projection' => [
                    'kind' => 'legacy', 'state' => 'actionable', 'title' => $value->module->title,
                    'context_label' => 'Training Legacy',
                    'status_label' => $value->status === 'in_progress' ? 'Sedang dipelajari' : 'Siap dimulai',
                    'next_step_label' => null, 'progress' => null, 'available_at' => null, 'authoritative_due_at' => null,
                    'action_label' => $value->status === 'in_progress' ? 'Lanjutkan Training Legacy' : 'Mulai Training Legacy',
                    'action_url' => route('user.training.show', $value),
                    'message' => 'Aktivitas kompatibilitas yang ditugaskan sebelum cutover Course.', 'contexts' => [],
                ],
            ])->values()->all();
    }

    /**
     * @param  list<int>  $assignmentIds
     * @return array<int, array{contexts: list<array{type: string, label: string}>, due_at: ?string}>
     */
    private function courseMetadata(User $learner, array $assignmentIds): array
    {
        $metadata = collect($assignmentIds)
            ->mapWithKeys(fn (int $id): array => [$id => ['contexts' => [], 'due_at' => null]])
            ->all();
        if ($assignmentIds === []) {
            return $metadata;
        }

        AwarenessProgramAssignmentResolution::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('course_assignment_id', $assignmentIds)
            ->with('participant.program:id,name,status,due_at')
            ->get()
            ->each(function (AwarenessProgramAssignmentResolution $resolution) use (&$metadata): void {
                $program = $resolution->participant?->program;
                $assignmentId = $resolution->course_assignment_id;
                if ($assignmentId === null || $program === null) {
                    return;
                }
                $metadata[$assignmentId]['contexts'][] = ['type' => 'Program', 'label' => $program->name];
                if (in_array($program->status->value, ['scheduled', 'active'], true) && $program->due_at !== null) {
                    $dueAt = $program->due_at->toIso8601String();
                    if ($metadata[$assignmentId]['due_at'] === null || $dueAt < $metadata[$assignmentId]['due_at']) {
                        $metadata[$assignmentId]['due_at'] = $dueAt;
                    }
                }
            });

        LearningPathAssignmentCourse::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('course_assignment_id', $assignmentIds)
            ->with('pathAssignment:id,path_name_snapshot')
            ->get()
            ->each(function (LearningPathAssignmentCourse $pathCourse) use (&$metadata): void {
                if ($pathCourse->course_assignment_id !== null && $pathCourse->pathAssignment !== null) {
                    $metadata[$pathCourse->course_assignment_id]['contexts'][] = [
                        'type' => 'Learning Path',
                        'label' => $pathCourse->pathAssignment->path_name_snapshot,
                    ];
                }
            });

        foreach ($metadata as &$value) {
            $value['contexts'] = collect($value['contexts'])
                ->unique(fn (array $context): string => $context['type'].'|'.$context['label'])
                ->values()->all();
        }

        return $metadata;
    }

    /** @return array<string, int|string|null> */
    private function learningOutcome(?array $assessment): array
    {
        if ($assessment === null) {
            return $this->emptyLearningOutcome();
        }

        return [
            'baseline_pretest_score' => $assessment['baseline_pretest_score'],
            'best_posttest_score' => $assessment['best_posttest_score'],
            'learning_gain' => $assessment['learning_gain'],
            'baseline_submitted_at' => $assessment['pretest_submitted_at'],
            'best_posttest_submitted_at' => $assessment['best_posttest_submitted_at'],
        ];
    }

    /** @param list<array<string, mixed>> $completed */
    private function completedLearningOutcome(User $learner, array $completed, bool $runtimeAvailable): array
    {
        if (! $runtimeAvailable || $completed === []) {
            return $this->emptyLearningOutcome();
        }

        $assignment = $this->ownedAssignment($learner, (int) $completed[0]['id']);
        $runtime = $this->courses->course($learner, $assignment);

        return $this->learningOutcome($runtime['awareness_assessment'] ?? null);
    }

    /** @return array<string, null> */
    private function emptyLearningOutcome(): array
    {
        return [
            'baseline_pretest_score' => null,
            'best_posttest_score' => null,
            'learning_gain' => null,
            'baseline_submitted_at' => null,
            'best_posttest_submitted_at' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function emptyPrimaryAction(): array
    {
        return [
            'kind' => 'none', 'state' => 'empty',
            'title' => 'Belum ada aktivitas yang perlu dikerjakan',
            'context_label' => null, 'status_label' => 'Tidak ada tindakan',
            'next_step_label' => null, 'progress' => null, 'available_at' => null,
            'authoritative_due_at' => null, 'action_label' => null, 'action_url' => null,
            'message' => 'Aktivitas baru akan muncul di sini setelah ditugaskan kepada Anda.',
            'contexts' => [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function compatibilityContinue(array $primary): ?array
    {
        if ($primary['kind'] !== 'course') {
            return null;
        }

        return [
            'state' => $primary['state'] === 'paused' ? 'paused' : 'available',
            'title' => $primary['title'], 'next_item' => $primary['next_step_label'],
            'progress' => $primary['progress'], 'status_label' => $primary['status_label'],
            'message' => $primary['message'], 'action_label' => $primary['action_label'],
            'action_url' => $primary['action_url'], 'contexts' => $primary['contexts'],
            'saved_progress' => $primary['state'] === 'paused'
                ? ['completed_items' => $primary['progress']['required_completed'] ?? 0]
                : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $currentLearning
     * @param  list<array<string, mixed>>  $remediations
     * @return list<array<string, mixed>>
     */
    private function compatibilityActions(User $learner, array $currentLearning, array $remediations, bool $runtimeAvailable): array
    {
        $actions = collect();
        $attention = collect($currentLearning)->firstWhere('status', CourseAssignmentStatus::NeedsAttention->value);
        if ($attention !== null) {
            $runtime = $runtimeAvailable
                ? $this->courses->course($learner, $this->ownedAssignment($learner, (int) $attention['id']))
                : null;
            $recovery = $runtime['recovery'] ?? null;
            $actions->push([
                'kind' => 'needs_attention', 'label' => 'Perlu perhatian',
                'title' => $runtime['continue_learning']['title'] ?? $attention['title'],
                'context' => ($runtime['continue_learning'] ?? null) === null ? null : $attention['title'],
                'message' => $recovery['message'] ?? 'Course ini memerlukan tindakan sebelum dapat dilanjutkan. Progres Anda tetap tersimpan.',
                'action_label' => $runtimeAvailable ? ($recovery['action_label'] ?? 'Lihat tindakan diperlukan') : null,
                'action_url' => $runtimeAvailable ? ($recovery['action_url'] ?? route('user.courses.show', $attention['id'])) : null,
            ]);
        }
        $remediation = collect($remediations)->first();
        if ($remediation !== null) {
            $available = $runtimeAvailable && $remediation['display_state'] === 'available';
            $actions->push([
                'kind' => 'additional_learning', 'label' => 'Additional Learning',
                'title' => $remediation['course_title'], 'context' => null,
                'message' => $available
                    ? 'Selesaikan pembelajaran ini sebelum kembali ke Course Anda.'
                    : 'Pembelajaran tambahan tersimpan dan belum dapat dibuka saat ini.',
                'action_label' => $available ? str_replace('belajar', 'Additional Learning', $remediation['action_label']) : null,
                'action_url' => $available ? $remediation['action_url'] : null,
            ]);
        }

        return $actions->take(2)->values()->all();
    }

    /** @param array<string, mixed> $programIndex @param array<string, mixed> $pathIndex */
    private function learningSummary(User $learner, array $programIndex, array $pathIndex): array
    {
        $statuses = CourseAssignment::query()
            ->where('tenant_id', $learner->tenant_id)->where('learner_id', $learner->id)
            ->whereIn('status', [...CourseAssignmentStatus::openValues(), CourseAssignmentStatus::Completed->value])
            ->pluck('status');
        $programs = collect($programIndex['programs']);
        $activePaths = count($pathIndex['active_paths']);
        $completedPaths = count($pathIndex['completed_paths']);

        return [
            'courses' => [
                'label' => 'Course', 'total' => $statuses->count(),
                'active' => $statuses->filter(fn (mixed $status): bool => $status instanceof CourseAssignmentStatus && in_array($status->value, CourseAssignmentStatus::openValues(), true))->count(),
                'completed' => $statuses->filter(fn (mixed $status): bool => $status === CourseAssignmentStatus::Completed)->count(),
                'url' => route('user.courses.index'),
            ],
            'programs' => [
                'label' => 'Program', 'total' => $programs->count(),
                'active' => $programs->whereIn('status', ['scheduled', 'active'])->count(),
                'completed' => $programs->where('status', 'completed')->count(),
                'url' => route('user.programs.index'),
            ],
            'paths' => [
                'label' => 'Learning Path', 'total' => $activePaths + $completedPaths,
                'active' => $activePaths, 'completed' => $completedPaths, 'url' => null,
            ],
        ];
    }

    /** @param list<array<string, mixed>> $programs @return list<array<string, mixed>> */
    private function dueSoon(array $programs): array
    {
        $cutoff = CarbonImmutable::now()->addDays(30);

        return collect($programs)
            ->filter(fn (array $program): bool => $program['due_at'] !== null
                && $program['completed_course_count'] < $program['course_count']
                && CarbonImmutable::parse($program['due_at'])->lessThanOrEqualTo($cutoff))
            ->sortBy('due_at')->take(3)
            ->map(fn (array $program): array => [
                'title' => $program['name'], 'due_at' => $program['due_at'],
                'is_overdue' => $program['is_overdue'],
                'completed_courses' => $program['completed_course_count'],
                'total_courses' => $program['course_count'], 'action_url' => $program['detail_url'],
            ])->values()->all();
    }

    /** @param list<array<string, mixed>> $history */
    private function recentAchievement(array $history): ?array
    {
        $item = collect($history)->first(fn (array $value): bool => $value['completed_at'] !== null);
        if ($item === null) {
            return null;
        }

        return [
            'title' => $item['title'], 'completed_at' => $item['completed_at'],
            'action_label' => $item['certificate_available'] ? 'Lihat sertifikat' : null,
            'action_url' => $item['certificate_available'] ? route('user.courses.certificate', $item['id']) : null,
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
            $this->ctfAwareness->eligibleWeight(), null,
            PhishingTarget::query()->where('user_id', $learner->id)
                ->whereHas('campaign', fn ($query) => $query->where('tenant_id', $tenantId))->get(),
        );

        return ['overall' => $score['overall'], 'action_url' => route('user.score')];
    }

    private function ownedAssignment(User $learner, int $id): CourseAssignment
    {
        return CourseAssignment::query()
            ->where('tenant_id', $learner->tenant_id)->where('learner_id', $learner->id)
            ->findOrFail($id);
    }

    private function authorize(User $learner): void
    {
        abort_unless(
            $learner->is_active && ! $learner->trashed() && $learner->isUser() && $learner->tenant_id !== null,
            403,
        );
    }
}

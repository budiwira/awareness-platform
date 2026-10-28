<?php

namespace App\Services;

use App\Enums\AwarenessProgramStatus;
use App\Enums\CourseAssignmentStatus;
use App\Models\AwarenessProgram;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\AwarenessProgramCourse;
use App\Models\AwarenessProgramParticipant;
use App\Models\CourseVersion;
use App\Models\User;

class AwarenessProgramLearnerReadModel
{
    /** @return array<string, mixed> */
    public function index(User $learner): array
    {
        $this->authorize($learner);

        $programs = AwarenessProgramParticipant::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereHas('program', fn ($query) => $query->whereIn('status', [
                AwarenessProgramStatus::Scheduled->value,
                AwarenessProgramStatus::Active->value,
                AwarenessProgramStatus::Completed->value,
            ]))
            ->with([
                'program:id,tenant_id,name,status,start_at,due_at,completed_at',
                'program.programCourses:id,tenant_id,awareness_program_id',
                'resolutions:id,awareness_program_participant_id,awareness_program_course_id,course_assignment_id,outcome',
                'resolutions.assignment:id,status',
            ])
            ->get()
            ->sortByDesc(fn (AwarenessProgramParticipant $participant): string => $participant->program->start_at?->toIso8601String() ?? '')
            ->map(fn (AwarenessProgramParticipant $participant): array => $this->summary($participant))
            ->values()
            ->all();

        return ['programs' => $programs];
    }

    /** @return array<string, mixed> */
    public function detail(User $learner, AwarenessProgram $program): array
    {
        $this->authorize($learner);
        $participant = AwarenessProgramParticipant::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('awareness_program_id', $program->id)
            ->where('learner_id', $learner->id)
            ->with([
                'program:id,tenant_id,name,description,status,start_at,due_at,completed_at',
                'program.programCourses:id,tenant_id,awareness_program_id,course_version_id,position',
                'program.programCourses.courseVersion:id,title,version_number',
                'resolutions:id,awareness_program_participant_id,awareness_program_course_id,course_assignment_id,outcome',
                'resolutions.assignment:id,status',
                'resolutions.assignment.certificate:id,course_assignment_id',
            ])
            ->first();
        abort_unless($participant !== null, 404);

        $summary = $this->summary($participant);
        $resolutions = $participant->resolutions->keyBy('awareness_program_course_id');
        $courses = $participant->program->programCourses->map(function (AwarenessProgramCourse $programCourse) use ($resolutions): array {
            /** @var AwarenessProgramAssignmentResolution|null $resolution */
            $resolution = $resolutions->get($programCourse->id);
            $assignment = $resolution?->assignment;
            $state = match (true) {
                $resolution === null => 'upcoming',
                $resolution->outcome->value === 'blocked' => 'blocked',
                $assignment?->status === CourseAssignmentStatus::Completed => 'completed',
                $assignment?->status === CourseAssignmentStatus::NeedsAttention => 'needs_attention',
                $assignment !== null && in_array($assignment->status, [
                    CourseAssignmentStatus::Assigned,
                    CourseAssignmentStatus::InProgress,
                ], true) => 'current',
                default => 'blocked',
            };

            $version = $programCourse->getRelation('courseVersion');
            $versionProjection = $version instanceof CourseVersion
                ? ['title' => $version->title, 'version_number' => $version->version_number]
                : ['title' => 'Course dalam Program', 'version_number' => null];

            return [
                ...$versionProjection,
                'position' => $programCourse->position,
                'state' => $state,
                'state_label' => match ($state) {
                    'upcoming' => 'Akan datang',
                    'completed' => 'Selesai',
                    'current' => 'Sedang dipelajari',
                    'needs_attention' => 'Tinjau pembelajaran',
                    default => 'Tidak tersedia saat ini',
                },
                'action_label' => match ($state) {
                    'current' => 'Lanjutkan Course',
                    'needs_attention' => 'Lihat Course',
                    default => null,
                },
                'action_url' => match ($state) {
                    'current' => route('user.courses.continue', $assignment),
                    'needs_attention' => route('user.courses.show', $assignment),
                    default => null,
                },
                'certificate_url' => $state === 'completed' && $assignment?->certificate !== null
                    ? route('user.courses.certificate', $assignment)
                    : null,
            ];
        })->all();

        $continueCourse = collect($courses)->first(fn (array $course): bool => $course['action_url'] !== null);

        return $summary + [
            'description' => $participant->program->description,
            'completed_at' => $participant->program->completed_at?->toIso8601String(),
            'continue_action' => $continueCourse === null ? null : [
                'label' => $continueCourse['action_label'],
                'url' => $continueCourse['action_url'],
            ],
            'courses' => $courses,
        ];
    }

    /** @return array<string, mixed> */
    private function summary(AwarenessProgramParticipant $participant): array
    {
        $program = $participant->program;
        $courseCount = $program->programCourses->count();
        $completedCount = $participant->resolutions->filter(
            fn (AwarenessProgramAssignmentResolution $resolution): bool => $resolution->assignment?->status === CourseAssignmentStatus::Completed
        )->count();
        $blockedCount = $participant->resolutions->filter(
            fn (AwarenessProgramAssignmentResolution $resolution): bool => $resolution->outcome->value === 'blocked'
        )->count();
        $incomplete = $completedCount < $courseCount;

        return [
            'id' => $program->id,
            'name' => $program->name,
            'status' => $program->status->value,
            'start_at' => $program->start_at?->toIso8601String(),
            'due_at' => $program->due_at?->toIso8601String(),
            'course_count' => $courseCount,
            'completed_course_count' => $completedCount,
            'blocked_course_count' => $blockedCount,
            'progress_percentage' => $courseCount > 0 ? (int) round($completedCount / $courseCount * 100) : 0,
            'learning_complete' => $courseCount > 0 && $completedCount === $courseCount,
            'is_overdue' => $incomplete && $program->due_at?->isPast() === true,
            'detail_url' => route('user.programs.show', $program),
        ];
    }

    private function authorize(User $learner): void
    {
        abort_unless($learner->is_active && ! $learner->trashed() && $learner->isUser() && $learner->tenant_id !== null, 403);
    }
}

<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\CourseAssignment;
use App\Models\CourseCaseStudySubmission;
use App\Models\CourseCertificate;
use App\Models\CourseItemCompletion;
use App\Models\CourseVideoProgress;
use App\Models\LearningItem;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CourseCompletionService
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
        private readonly CourseAssignmentLifecycleService $lifecycle,
    ) {}

    public function completeArticle(User $learner, CourseAssignment $assignment, int $itemId): CourseItemCompletion
    {
        return $this->completeItem($learner, $assignment, $itemId, 'article');
    }

    public function completeVideo(User $learner, CourseAssignment $assignment, int $itemId): CourseItemCompletion
    {
        return $this->completeItem($learner, $assignment, $itemId, 'video');
    }

    private function completeItem(User $learner, CourseAssignment $assignment, int $itemId, string $method): CourseItemCompletion
    {
        return DB::transaction(function () use ($learner, $assignment, $itemId, $method): CourseItemCompletion {
            $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->runtime->assertReadable($learner, $locked);

            $existing = CourseItemCompletion::query()
                ->where('course_assignment_id', $locked->id)
                ->where('learning_item_id', $itemId)
                ->first();
            if ($existing) {
                return $existing;
            }

            $this->runtime->assertMutable($learner, $locked);
            $itemState = $this->sequential->itemState($locked, $itemId);
            abort_if($itemState === null, 404);
            abort_unless($itemState['accessible'], 403, 'Item Course masih terkunci.');
            abort_unless($itemState['item']->type === $method, 422, 'Metode penyelesaian tidak sesuai tipe item.');
            if ($method === 'video') {
                abort_unless(CourseVideoProgress::query()
                    ->where('course_assignment_id', $locked->id)
                    ->where('learning_item_id', $itemId)
                    ->whereNotNull('completed_at')
                    ->exists(), 422, 'Video belum mencapai cakupan tonton minimum.');
            }

            CourseItemCompletion::query()->insertOrIgnore([
                'course_assignment_id' => $locked->id,
                'tenant_id' => $locked->tenant_id,
                'learning_item_id' => $itemId,
                'completion_method' => $method,
                'completed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->lifecycle->start($locked);

            $this->reconcileLocked($learner, $locked);

            return CourseItemCompletion::query()
                ->where('course_assignment_id', $locked->id)
                ->where('learning_item_id', $itemId)
                ->firstOrFail();
        }, 3);
    }

    public function reconcile(CourseAssignment $assignment, User $learner): CourseAssignment
    {
        return DB::transaction(function () use ($assignment, $learner): CourseAssignment {
            $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->runtime->assertMutable($learner, $locked);
            $this->reconcileLocked($learner, $locked);

            return $locked->fresh();
        }, 3);
    }

    public function completePassedQuizLocked(User $learner, CourseAssignment $assignment, LearningItem $item, QuizAttempt $attempt): CourseItemCompletion
    {
        abort_unless($attempt->passed === true && $attempt->status === 'submitted', 422, 'Quiz hanya dapat diselesaikan setelah lulus.');
        abort_unless($attempt->course_assignment_id === $assignment->id && $attempt->learning_item_id === $item->id, 422, 'Attempt Quiz tidak sesuai item Course.');
        abort_unless($item->type === 'quiz', 422, 'Item Course bukan Quiz.');

        CourseItemCompletion::query()->insertOrIgnore([
            'course_assignment_id' => $assignment->id,
            'tenant_id' => $assignment->tenant_id,
            'learning_item_id' => $item->id,
            'completion_method' => 'quiz',
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->lifecycle->start($assignment);
        if ($assignment->status === CourseAssignmentStatus::NeedsAttention) {
            $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress])->save();
        }
        $this->reconcileLocked($learner, $assignment);

        return CourseItemCompletion::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $item->id)
            ->firstOrFail();
    }

    public function completeSubmittedPretestLocked(User $learner, CourseAssignment $assignment, LearningItem $item, QuizAttempt $attempt): CourseItemCompletion
    {
        abort_unless($attempt->status === 'submitted' && $attempt->score !== null, 422, 'Baseline Pretest memerlukan submission yang valid.');
        abort_unless($attempt->course_assignment_id === $assignment->id && $attempt->learning_item_id === $item->id, 422, 'Attempt Pretest tidak sesuai item Course.');
        abort_unless($item->type === 'quiz', 422, 'Item Course bukan Quiz.');
        abort_unless(QuizPlacement::query()->where('learning_item_id', $item->id)->where('purpose', CourseAssessmentPolicy::PRETEST)->exists(), 422, 'Item Course bukan Pretest.');

        CourseItemCompletion::query()->insertOrIgnore([
            'course_assignment_id' => $assignment->id,
            'tenant_id' => $assignment->tenant_id,
            'learning_item_id' => $item->id,
            'completion_method' => 'quiz',
            'completed_at' => $attempt->submitted_at,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->lifecycle->start($assignment);
        $this->reconcileLocked($learner, $assignment);
        Audit::logAs($learner, 'course.pretest_baseline_established', $attempt, [
            'course_assignment_id' => $assignment->id,
            'learning_item_id' => $item->id,
            'score' => $attempt->score,
        ]);

        return CourseItemCompletion::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $item->id)
            ->firstOrFail();
    }

    public function completeSubmittedCaseStudyLocked(User $learner, CourseAssignment $assignment, LearningItem $item, CourseCaseStudySubmission $submission): CourseItemCompletion
    {
        abort_unless($item->type === 'case_study', 422, 'Item Course bukan Case Study.');
        abort_unless(
            $submission->course_assignment_id === $assignment->id
            && $submission->course_version_id === $assignment->course_version_id
            && $submission->learning_item_id === $item->id
            && $submission->tenant_id === $assignment->tenant_id
            && $submission->user_id === $learner->id,
            422,
            'Submission Case Study tidak sesuai item Course.',
        );
        $sceneCount = $item->caseStudyContent()->firstOrFail()->scenes()->count();
        abort_unless($sceneCount > 0 && $submission->decisions()->count() === $sceneCount, 422, 'Submission Case Study belum lengkap.');

        CourseItemCompletion::query()->insertOrIgnore([
            'course_assignment_id' => $assignment->id,
            'tenant_id' => $assignment->tenant_id,
            'learning_item_id' => $item->id,
            'completion_method' => 'case_study',
            'completed_at' => $submission->completed_at,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->lifecycle->start($assignment);
        if ($assignment->status === CourseAssignmentStatus::NeedsAttention) {
            $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress])->save();
        }
        $this->reconcileLocked($learner, $assignment);

        return CourseItemCompletion::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $item->id)
            ->firstOrFail();
    }

    private function reconcileLocked(User $learner, CourseAssignment $assignment): void
    {
        $requiredIds = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $assignment->course_version_id)
            ->where('learning_items.is_required', true)
            ->pluck('learning_items.id');
        $completedRequired = $assignment->completions()->whereIn('learning_item_id', $requiredIds)->count();

        if ($requiredIds->count() !== $completedRequired) {
            return;
        }

        if ($assignment->status === CourseAssignmentStatus::Completed) {
            $this->issueCertificateLocked($learner, $assignment);

            return;
        }

        if ($assignment->status === CourseAssignmentStatus::NeedsAttention) {
            $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress])->save();
        }
        $assignment->forceFill([
            'status' => CourseAssignmentStatus::Completed,
            'completed_at' => now(),
        ])->save();

        Audit::logAs($learner, 'course.completed', $assignment, [
            'course_id' => $assignment->course_id,
            'course_version_id' => $assignment->course_version_id,
        ]);
        $this->issueCertificateLocked($learner, $assignment);
        $assignmentId = (int) $assignment->id;
        DB::afterCommit(static function () use ($assignmentId, $learner): void {
            app(LearningPathAssignmentService::class)->reconcileLinkedCourseAssignment($assignmentId, $learner);
            app(CourseTargetedRemediationService::class)->reconcileLinkedCourseAssignment($assignmentId, $learner);
        });
    }

    private function issueCertificateLocked(User $learner, CourseAssignment $assignment): CourseCertificate
    {
        $existing = CourseCertificate::query()->where('course_assignment_id', $assignment->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $assignment->loadMissing('courseVersion:id,course_id,title,version_number');
        $certificate = CourseCertificate::forceCreate([
            'verification_code' => (string) Str::uuid(),
            'tenant_id' => $assignment->tenant_id,
            'course_assignment_id' => $assignment->id,
            'learner_id' => $assignment->learner_id,
            'course_id' => $assignment->course_id,
            'course_version_id' => $assignment->course_version_id,
            'learner_name_snapshot' => $learner->name,
            'course_title_snapshot' => $assignment->courseVersion->title,
            'course_version_snapshot' => 'v'.$assignment->courseVersion->version_number,
            'issued_at' => $assignment->completed_at,
        ]);

        Audit::logAs($learner, 'course.certificate_issued', $certificate, [
            'course_assignment_id' => $assignment->id,
            'course_id' => $assignment->course_id,
            'course_version_id' => $assignment->course_version_id,
        ]);

        return $certificate;
    }
}

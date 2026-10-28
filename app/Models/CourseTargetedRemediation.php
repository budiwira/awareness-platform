<?php

namespace App\Models;

use App\Enums\CourseTargetedRemediationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseTargetedRemediation extends Model
{
    protected $guarded = [
        'id', 'tenant_id', 'learner_id', 'source_course_assignment_id',
        'source_learning_item_id', 'source_quiz_attempt_id', 'source_course_id',
        'source_course_version_id', 'target_course_id', 'target_course_version_id',
        'target_course_assignment_id', 'reason', 'assigned_by', 'assigned_at', 'status',
    ];

    protected $casts = [
        'status' => CourseTargetedRemediationStatus::class,
        'assigned_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_id')->withTrashed();
    }

    /** @return BelongsTo<CourseAssignment, $this> */
    public function sourceAssignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'source_course_assignment_id');
    }

    /** @return BelongsTo<CourseAssignment, $this> */
    public function targetAssignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'target_course_assignment_id');
    }

    /** @return BelongsTo<LearningItem, $this> */
    public function sourceLearningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class, 'source_learning_item_id');
    }

    /** @return BelongsTo<QuizAttempt, $this> */
    public function sourceQuizAttempt(): BelongsTo
    {
        return $this->belongsTo(QuizAttempt::class, 'source_quiz_attempt_id');
    }

    /** @return BelongsTo<Course, $this> */
    public function targetCourse(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'target_course_id');
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function targetCourseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'target_course_version_id');
    }
}

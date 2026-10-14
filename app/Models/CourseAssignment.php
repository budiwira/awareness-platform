<?php

namespace App\Models;

use App\Enums\CourseAssignmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CourseAssignment extends Model
{
    protected $guarded = ['id', 'tenant_id', 'learner_id', 'course_id', 'course_version_id', 'assigned_by', 'status', 'assigned_at'];

    protected $casts = [
        'status' => CourseAssignmentStatus::class,
        'assigned_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_id');
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return HasMany<CourseItemCompletion, $this> */
    public function completions(): HasMany
    {
        return $this->hasMany(CourseItemCompletion::class);
    }

    /** @return HasMany<CourseVideoProgress, $this> */
    public function videoProgress(): HasMany
    {
        return $this->hasMany(CourseVideoProgress::class);
    }

    /** @return HasMany<CourseVideoPlaybackSession, $this> */
    public function videoPlaybackSessions(): HasMany
    {
        return $this->hasMany(CourseVideoPlaybackSession::class);
    }

    /** @return HasMany<QuizAttempt, $this> */
    public function quizAttempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class);
    }

    /** @return HasMany<CourseQuizAttemptGrant, $this> */
    public function quizAttemptGrants(): HasMany
    {
        return $this->hasMany(CourseQuizAttemptGrant::class);
    }

    /** @return HasMany<CourseCaseStudySubmission, $this> */
    public function caseStudySubmissions(): HasMany
    {
        return $this->hasMany(CourseCaseStudySubmission::class);
    }

    /** @return HasOne<CourseCertificate, $this> */
    public function certificate(): HasOne
    {
        return $this->hasOne(CourseCertificate::class);
    }
}

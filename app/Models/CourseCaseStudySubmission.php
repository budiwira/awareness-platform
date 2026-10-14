<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseCaseStudySubmission extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'tenant_id', 'user_id', 'course_assignment_id', 'course_version_id', 'learning_item_id', 'score', 'submitted_at', 'completed_at', 'created_at'];

    protected $casts = [
        'score' => 'integer',
        'submitted_at' => 'datetime',
        'completed_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'course_assignment_id');
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }

    /** @return HasMany<CourseCaseStudyDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(CourseCaseStudyDecision::class, 'submission_id');
    }
}

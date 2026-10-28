<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningPathAssignmentCourse extends Model
{
    protected $guarded = ['id', 'learning_path_assignment_id', 'tenant_id', 'learner_id', 'course_id', 'course_version_id', 'position', 'is_required', 'course_assignment_id'];

    protected $casts = ['position' => 'integer', 'is_required' => 'boolean'];

    /** @return BelongsTo<LearningPathAssignment, $this> */
    public function pathAssignment(): BelongsTo
    {
        return $this->belongsTo(LearningPathAssignment::class, 'learning_path_assignment_id');
    }

    /** @return BelongsTo<CourseAssignment, $this> */
    public function courseAssignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class);
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }
}

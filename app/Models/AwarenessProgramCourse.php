<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AwarenessProgramCourse extends Model
{
    protected $guarded = ['id', 'tenant_id', 'course_version_id', 'created_at', 'updated_at'];

    /** @return BelongsTo<AwarenessProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(AwarenessProgram::class, 'awareness_program_id');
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
}

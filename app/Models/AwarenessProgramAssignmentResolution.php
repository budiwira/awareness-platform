<?php

namespace App\Models;

use App\Enums\AwarenessProgramResolutionOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AwarenessProgramAssignmentResolution extends Model
{
    protected $guarded = ['id', 'tenant_id', 'awareness_program_id', 'awareness_program_participant_id', 'awareness_program_course_id', 'learner_id', 'course_id', 'course_version_id', 'course_assignment_id', 'outcome', 'blocked_reason', 'resolved_at'];

    protected $casts = ['outcome' => AwarenessProgramResolutionOutcome::class, 'resolved_at' => 'datetime'];

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'course_assignment_id');
    }

    /** @return BelongsTo<AwarenessProgramParticipant, $this> */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(AwarenessProgramParticipant::class, 'awareness_program_participant_id');
    }

    /** @return BelongsTo<AwarenessProgramCourse, $this> */
    public function programCourse(): BelongsTo
    {
        return $this->belongsTo(AwarenessProgramCourse::class, 'awareness_program_course_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseCertificate extends Model
{
    protected $guarded = ['id', 'verification_code', 'tenant_id', 'course_assignment_id', 'learner_id', 'course_id', 'course_version_id', 'learner_name_snapshot', 'course_title_snapshot', 'course_version_snapshot', 'issued_at'];

    protected $casts = ['issued_at' => 'datetime'];

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'course_assignment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_id');
    }
}

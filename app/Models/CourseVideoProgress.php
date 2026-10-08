<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseVideoProgress extends Model
{
    protected $guarded = ['id', 'tenant_id', 'course_assignment_id', 'learning_item_id', 'completed_at'];

    protected $casts = [
        'watched_ranges' => 'array',
        'covered_duration_ms' => 'integer',
        'completed_at' => 'datetime',
    ];

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'course_assignment_id');
    }

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }
}

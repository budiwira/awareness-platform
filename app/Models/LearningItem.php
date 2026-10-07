<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningItem extends Model
{
    protected $fillable = [
        'type',
        'title',
        'position',
        'is_required',
        'estimated_duration_seconds',
    ];

    protected $casts = [
        'is_required' => 'boolean',
    ];

    /** @return BelongsTo<CourseModule, $this> */
    public function courseModule(): BelongsTo
    {
        return $this->belongsTo(CourseModule::class);
    }
}

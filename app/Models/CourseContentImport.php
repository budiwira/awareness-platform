<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseContentImport extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'imported_at' => 'datetime',
    ];

    /** @return BelongsTo<CourseVersion, $this> */
    public function targetCourseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'target_course_version_id');
    }

    /** @return BelongsTo<LearningItem, $this> */
    public function targetLearningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class, 'target_learning_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}

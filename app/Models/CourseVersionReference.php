<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseVersionReference extends Model
{
    protected $fillable = ['course_version_id', 'label', 'url', 'position'];

    /** @return BelongsTo<CourseVersion, $this> */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }
}

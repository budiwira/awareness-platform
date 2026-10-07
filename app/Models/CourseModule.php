<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseModule extends Model
{
    protected $fillable = [
        'title',
        'description',
        'position',
    ];

    /** @return BelongsTo<CourseVersion, $this> */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }

    /** @return HasMany<LearningItem, $this> */
    public function learningItems(): HasMany
    {
        return $this->hasMany(LearningItem::class)->orderBy('position');
    }
}

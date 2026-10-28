<?php

namespace App\Models;

use App\Enums\LearningPathStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property LearningPathStatus $status
 * @property int $course_count
 * @property int $required_course_count
 */
class LearningPath extends Model
{
    protected $fillable = ['code', 'name', 'description', 'status', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['status' => LearningPathStatus::class];
    }

    /** @return HasMany<LearningPathCourse, $this> */
    public function courseEntries(): HasMany
    {
        return $this->hasMany(LearningPathCourse::class)->orderBy('position');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }
}

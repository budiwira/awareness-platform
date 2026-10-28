<?php

namespace App\Models;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\LearningPathAssignmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LearningPathAssignment extends Model
{
    protected $guarded = ['id', 'tenant_id', 'learner_id', 'learning_path_id', 'path_code_snapshot', 'path_name_snapshot', 'path_description_snapshot', 'completion_policy', 'status', 'assigned_by', 'assigned_at'];

    protected $casts = [
        'status' => LearningPathAssignmentStatus::class,
        'completion_policy' => AwarenessProgramCompletionPolicy::class,
        'assigned_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    /** @return BelongsTo<LearningPath, $this> */
    public function learningPath(): BelongsTo
    {
        return $this->belongsTo(LearningPath::class);
    }

    /** @return BelongsTo<User, $this> */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_id')->withTrashed();
    }

    /** @return HasMany<LearningPathAssignmentCourse, $this> */
    public function courseSnapshots(): HasMany
    {
        return $this->hasMany(LearningPathAssignmentCourse::class)->orderBy('position');
    }
}

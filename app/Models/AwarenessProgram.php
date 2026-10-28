<?php

namespace App\Models;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\AwarenessProgramStatus;
use App\Enums\AwarenessProgramTargetType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AwarenessProgram extends Model
{
    protected $fillable = ['name', 'description', 'target_type', 'completion_policy', 'start_at', 'due_at'];

    protected $casts = [
        'status' => AwarenessProgramStatus::class,
        'target_type' => AwarenessProgramTargetType::class,
        'completion_policy' => AwarenessProgramCompletionPolicy::class,
        'start_at' => 'datetime',
        'due_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'activated_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /** @return HasMany<AwarenessProgramCourse, $this> */
    public function programCourses(): HasMany
    {
        return $this->hasMany(AwarenessProgramCourse::class)->orderBy('position');
    }

    /** @return HasMany<AwarenessProgramOrganizationalUnit, $this> */
    public function targetUnits(): HasMany
    {
        return $this->hasMany(AwarenessProgramOrganizationalUnit::class)->orderBy('id');
    }

    /** @return HasMany<AwarenessProgramParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(AwarenessProgramParticipant::class)->orderBy('learner_id');
    }

    /** @return HasMany<AwarenessProgramAssignmentResolution, $this> */
    public function assignmentResolutions(): HasMany
    {
        return $this->hasMany(AwarenessProgramAssignmentResolution::class);
    }
}

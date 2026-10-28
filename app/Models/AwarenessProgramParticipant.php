<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AwarenessProgramParticipant extends Model
{
    protected $guarded = ['id', 'tenant_id', 'awareness_program_id', 'learner_id', 'organizational_unit_id', 'organizational_unit_code_snapshot', 'organizational_unit_name_snapshot'];

    /** @return BelongsTo<AwarenessProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(AwarenessProgram::class, 'awareness_program_id');
    }

    /** @return BelongsTo<User, $this> */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_id')->withTrashed();
    }

    /** @return HasMany<AwarenessProgramAssignmentResolution, $this> */
    public function resolutions(): HasMany
    {
        return $this->hasMany(AwarenessProgramAssignmentResolution::class, 'awareness_program_participant_id');
    }
}

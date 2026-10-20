<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtfEventTeamMember extends Model
{
    protected $fillable = ['tenant_id', 'event_id', 'team_id', 'participant_id', 'added_by'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CtfEvent::class, 'event_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(CtfEventTeam::class, 'team_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(CtfEventParticipant::class, 'participant_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by')->withTrashed();
    }
}

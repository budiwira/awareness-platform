<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtfEventAttempt extends Model
{
    protected $fillable = [
        'tenant_id', 'event_id', 'event_challenge_id', 'participant_id', 'actor_user_id',
        'team_id', 'outcome', 'submitted_at', 'grading_version',
    ];

    protected $casts = ['submitted_at' => 'immutable_datetime'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CtfEvent::class, 'event_id');
    }

    public function eventChallenge(): BelongsTo
    {
        return $this->belongsTo(CtfEventChallenge::class, 'event_challenge_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(CtfEventParticipant::class, 'participant_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id')->withTrashed();
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(CtfEventTeam::class, 'team_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtfEventSolve extends Model
{
    protected $fillable = [
        'tenant_id', 'event_id', 'event_challenge_id', 'participant_id', 'team_id',
        'solved_by_user_id', 'winning_attempt_id', 'awarded_points_snapshot', 'solved_at',
        'grading_version', 'provenance',
    ];

    protected $casts = ['awarded_points_snapshot' => 'integer', 'solved_at' => 'immutable_datetime'];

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

    public function team(): BelongsTo
    {
        return $this->belongsTo(CtfEventTeam::class, 'team_id');
    }

    public function solvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solved_by_user_id')->withTrashed();
    }

    public function winningAttempt(): BelongsTo
    {
        return $this->belongsTo(CtfEventAttempt::class, 'winning_attempt_id');
    }
}

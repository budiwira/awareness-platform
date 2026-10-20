<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CtfEventChallenge extends Model
{
    protected $fillable = ['tenant_id', 'event_id', 'challenge_id', 'challenge_version_id', 'points_snapshot', 'position'];

    protected $casts = ['points_snapshot' => 'integer', 'position' => 'integer'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CtfEvent::class, 'event_id');
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(CtfChallenge::class, 'challenge_id');
    }

    public function challengeVersion(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersion::class, 'challenge_version_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CtfEventAttempt::class, 'event_challenge_id');
    }

    public function solves(): HasMany
    {
        return $this->hasMany(CtfEventSolve::class, 'event_challenge_id');
    }
}

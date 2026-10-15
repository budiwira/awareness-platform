<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtfAttempt extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'challenge_version_id',
        'outcome',
        'submitted_at',
        'grading_version',
    ];

    protected $casts = ['submitted_at' => 'datetime'];

    public function challengeVersion(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersion::class, 'challenge_version_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

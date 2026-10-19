<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CtfChallengeVersionHint extends Model
{
    protected $fillable = [
        'position',
        'title',
        'body_html',
        'unlock_after_incorrect_attempts',
    ];

    protected $casts = [
        'position' => 'integer',
        'unlock_after_incorrect_attempts' => 'integer',
    ];

    public function challengeVersion(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersion::class, 'challenge_version_id');
    }

    public function unlocks(): HasMany
    {
        return $this->hasMany(CtfHintUnlock::class, 'hint_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtfHintUnlock extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected $casts = [
        'unlocked_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(CtfChallenge::class);
    }

    public function challengeVersion(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersion::class, 'challenge_version_id');
    }

    public function hint(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersionHint::class, 'hint_id');
    }
}

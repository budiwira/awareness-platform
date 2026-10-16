<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CtfChallengeVersion extends Model
{
    protected $fillable = [
        'challenge_id',
        'version_number',
        'state',
        'title',
        'description',
        'category',
        'difficulty',
        'points',
        'hint',
        'hint',
        'provenance',
        'created_by',
        'published_at',
        'retired_at',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'retired_at' => 'datetime',
    ];

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(CtfChallenge::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CtfAttempt::class, 'challenge_version_id');
    }
}

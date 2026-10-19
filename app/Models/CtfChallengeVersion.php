<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
        'review_required' => 'boolean',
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

    public function solves(): HasMany
    {
        return $this->hasMany(CtfSolve::class, 'challenge_version_id');
    }

    public function hints(): HasMany
    {
        return $this->hasMany(CtfChallengeVersionHint::class, 'challenge_version_id')->orderBy('position');
    }

    public function review(): HasOne
    {
        return $this->hasOne(CtfChallengeVersionReview::class, 'challenge_version_id');
    }
}

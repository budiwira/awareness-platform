<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtfChallengeVersionReview extends Model
{
    protected $fillable = [
        'solution_explanation_html',
        'security_concept_html',
        'common_mistakes_html',
        'remediation_html',
    ];

    public function challengeVersion(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersion::class, 'challenge_version_id');
    }
}

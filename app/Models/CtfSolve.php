<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $tenant_id
 * @property int $challenge_id
 * @property int $awarded_points_snapshot
 * @property Carbon $solved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read CtfChallenge $challenge
 */
class CtfSolve extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'tenant_id',
        'challenge_id',
        'challenge_version_id',
        'awarded_points_snapshot',
        'grading_version',
        'provenance',
        'solved_at',
    ];

    protected $casts = ['solved_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(CtfChallenge::class, 'challenge_id');
    }

    public function challengeVersion(): BelongsTo
    {
        return $this->belongsTo(CtfChallengeVersion::class, 'challenge_version_id');
    }
}

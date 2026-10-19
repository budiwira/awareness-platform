<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $title
 * @property string $description
 * @property string $category
 * @property string $difficulty
 * @property int $awareness_score_weight
 * @property string|null $hint
 * @property bool $is_active
 * @property string|null $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, CtfSolve> $solves
 */
class CtfChallenge extends Model
{
    use HasFactory;

    protected $fillable = ['title', 'description', 'category', 'difficulty', 'hint', 'is_active', 'status', 'awareness_score_weight', 'awareness_score_enabled'];

    protected $casts = [
        'is_active' => 'boolean',
        'awareness_score_enabled' => 'boolean',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (CtfChallenge $challenge): void {
            $challenge->awareness_score_enabled ??= $challenge->is_active ?? true;
            $challenge->lifecycle_state ??= $challenge->status === 'archived' ? 'archived' : 'active';
        });
    }

    public function solves(): HasMany
    {
        return $this->hasMany(CtfSolve::class, 'challenge_id');
    }
}

<?php

namespace App\Models;

use App\Support\Ctf\CtfFlagNormalizer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * @property int $id
 * @property string $title
 * @property string $description
 * @property string $category
 * @property string $difficulty
 * @property int $points
 * @property string $flag_hash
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

    protected $fillable = ['title', 'description', 'category', 'difficulty', 'points', 'flag', 'hint', 'is_active', 'status'];

    protected $casts = [
        'is_active' => 'boolean',
        'awareness_score_enabled' => 'boolean',
        'archived_at' => 'datetime',
    ];

    // Flag tidak boleh ikut ter-serialize ke response Inertia/API
    protected $hidden = ['flag', 'flag_hash'];

    protected static function booted(): void
    {
        static::creating(function (CtfChallenge $challenge): void {
            $challenge->awareness_score_weight ??= $challenge->points;
            $challenge->awareness_score_enabled ??= $challenge->is_active ?? true;
            $challenge->lifecycle_state ??= $challenge->status === 'archived' ? 'archived' : 'active';
        });
    }

    public static function normalizeLegacyFlag(string $flag): string
    {
        return CtfFlagNormalizer::legacy($flag);
    }

    public function setFlagAttribute(string $flag): void
    {
        $this->attributes['flag_hash'] = Hash::make(self::normalizeLegacyFlag($flag));
    }

    public function verifiesLegacyFlag(string $candidate): bool
    {
        return Hash::check(self::normalizeLegacyFlag($candidate), $this->flag_hash);
    }

    public function solves(): HasMany
    {
        return $this->hasMany(CtfSolve::class, 'challenge_id');
    }
}

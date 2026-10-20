<?php

namespace App\Models;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $tenant_id
 * @property CtfEventMode $mode
 * @property CtfEventStatus $status
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
class CtfEvent extends Model
{
    protected $fillable = [
        'tenant_id', 'mode', 'title', 'description', 'status', 'starts_at', 'ends_at',
        'created_by', 'scheduled_at', 'scheduled_by', 'activated_at', 'completed_at',
        'cancelled_at', 'cancelled_by', 'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'mode' => CtfEventMode::class,
            'status' => CtfEventStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'scheduled_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function scheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by')->withTrashed();
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withTrashed();
    }

    public function challenges(): HasMany
    {
        return $this->hasMany(CtfEventChallenge::class, 'event_id')->orderBy('position');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(CtfEventParticipant::class, 'event_id');
    }

    public function teams(): HasMany
    {
        return $this->hasMany(CtfEventTeam::class, 'event_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CtfEventAttempt::class, 'event_id');
    }

    public function solves(): HasMany
    {
        return $this->hasMany(CtfEventSolve::class, 'event_id');
    }
}

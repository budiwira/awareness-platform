<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $title
 * @property string|null $scenario
 * @property string|null $objectives
 * @property string|null $scope
 * @property list<string>|null $capability_codes
 * @property string $status
 * @property int $next_revision_number
 * @property int|null $current_published_revision_id
 * @property int|null $current_draft_revision_id
 * @property-read TtxScenarioRevision|null $currentPublishedRevision
 * @property-read TtxScenarioRevision|null $currentDraftRevision
 * @property-read Collection<int, TtxScenarioRevision> $revisions
 */
class TtxScenarioTemplate extends Model
{
    protected $fillable = [
        'title', 'scenario', 'objectives', 'scope', 'capability_codes', 'status',
        'next_revision_number', 'current_published_revision_id', 'current_draft_revision_id',
    ];

    protected $casts = ['capability_codes' => 'array', 'next_revision_number' => 'integer'];

    /** @return HasMany<TtxScenarioInjectTemplate, $this> */
    public function injects(): HasMany
    {
        return $this->hasMany(TtxScenarioInjectTemplate::class, 'scenario_template_id')->orderBy('order');
    }

    /** @return HasMany<TtxExercise, $this> */
    public function exercises(): HasMany
    {
        return $this->hasMany(TtxExercise::class, 'source_scenario_template_id');
    }

    /** @return HasMany<TtxScenarioRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(TtxScenarioRevision::class, 'scenario_template_id')->orderByDesc('revision_number');
    }

    /** @return BelongsTo<TtxScenarioRevision, $this> */
    public function currentPublishedRevision(): BelongsTo
    {
        return $this->belongsTo(TtxScenarioRevision::class, 'current_published_revision_id');
    }

    /** @return BelongsTo<TtxScenarioRevision, $this> */
    public function currentDraftRevision(): BelongsTo
    {
        return $this->belongsTo(TtxScenarioRevision::class, 'current_draft_revision_id');
    }
}

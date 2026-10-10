<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $title
 * @property string $scenario
 * @property string $objectives
 * @property string $scope
 * @property array<int, string>|null $capability_codes
 * @property int $injects_count
 * @property int|null $playbook_id
 * @property int|null $runbook_id
 * @property int|null $source_scenario_template_id
 * @property int|null $source_scenario_revision_id
 * @property string $phase
 * @property Carbon|null $scheduled_at
 * @property string|null $aar_notes
 * @property array|null $corrective_actions
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TtxPlaybook|null $playbook
 * @property-read TtxRunbook|null $runbook
 * @property-read Collection<int, TtxInject> $injects
 * @property-read Collection<int, TtxSession> $sessions
 * @property-read Collection<int, TtxTeam> $teams
 */
class TtxExercise extends Model
{
    protected $fillable = ['tenant_id', 'title', 'scenario', 'objectives', 'scope', 'playbook_id', 'runbook_id', 'phase', 'scheduled_at', 'aar_notes', 'corrective_actions'];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'corrective_actions' => 'array',
        'capability_codes' => 'array',
    ];

    public function playbook(): BelongsTo
    {
        return $this->belongsTo(TtxPlaybook::class, 'playbook_id');
    }

    public function sourceScenarioTemplate(): BelongsTo
    {
        return $this->belongsTo(TtxScenarioTemplate::class, 'source_scenario_template_id');
    }

    public function sourceScenarioRevision(): BelongsTo
    {
        return $this->belongsTo(TtxScenarioRevision::class, 'source_scenario_revision_id');
    }

    public function runbook(): BelongsTo
    {
        return $this->belongsTo(TtxRunbook::class, 'runbook_id');
    }

    /**
     * @return HasMany<TtxInject, $this>
     */
    public function injects(): HasMany
    {
        return $this->hasMany(TtxInject::class, 'exercise_id')->orderBy('order');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TtxSession::class, 'exercise_id');
    }

    /**
     * @return HasMany<TtxTeam, $this>
     */
    public function teams(): HasMany
    {
        return $this->hasMany(TtxTeam::class, 'exercise_id');
    }
}

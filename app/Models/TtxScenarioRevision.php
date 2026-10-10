<?php

namespace App\Models;

use App\Support\RichContentSanitizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TtxScenarioRevision extends Model
{
    protected $fillable = [
        'scenario_template_id', 'revision_number', 'status', 'title', 'scenario',
        'objectives', 'scope', 'capability_codes', 'published_at', 'created_by',
    ];

    protected $casts = [
        'revision_number' => 'integer',
        'capability_codes' => 'array',
        'published_at' => 'datetime',
    ];

    public function setScenarioAttribute(?string $value): void
    {
        $this->attributes['scenario'] = $value === null
            ? null
            : RichContentSanitizer::cleanTtxRichContent($value);
    }

    public function setObjectivesAttribute(?string $value): void
    {
        $this->attributes['objectives'] = $value === null
            ? null
            : RichContentSanitizer::cleanTtxRichContent($value);
    }

    public function scenarioTemplate(): BelongsTo
    {
        return $this->belongsTo(TtxScenarioTemplate::class, 'scenario_template_id');
    }

    public function injects(): HasMany
    {
        return $this->hasMany(TtxScenarioRevisionInject::class, 'revision_id')->orderBy('order');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

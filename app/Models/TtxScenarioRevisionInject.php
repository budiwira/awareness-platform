<?php

namespace App\Models;

use App\Support\RichContentSanitizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $revision_id
 * @property int $order
 * @property string $title
 * @property string|null $description
 * @property list<string>|null $capability_codes
 * @property string $status
 */
class TtxScenarioRevisionInject extends Model
{
    protected $fillable = [
        'revision_id', 'order', 'title', 'description', 'capability_codes', 'status',
    ];

    protected $casts = [
        'order' => 'integer',
        'capability_codes' => 'array',
    ];

    public function setDescriptionAttribute(?string $value): void
    {
        $this->attributes['description'] = $value === null
            ? null
            : RichContentSanitizer::cleanTtxRichContent($value);
    }

    /** @return BelongsTo<TtxScenarioRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(TtxScenarioRevision::class, 'revision_id');
    }
}

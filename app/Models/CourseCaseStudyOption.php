<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseCaseStudyOption extends Model
{
    protected $guarded = ['id', 'scene_id'];

    protected $hidden = ['quality', 'feedback'];

    /** @return BelongsTo<CourseCaseStudyScene, $this> */
    public function scene(): BelongsTo
    {
        return $this->belongsTo(CourseCaseStudyScene::class, 'scene_id');
    }

    /** @return HasMany<CourseCaseStudyDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(CourseCaseStudyDecision::class, 'selected_option_id');
    }
}

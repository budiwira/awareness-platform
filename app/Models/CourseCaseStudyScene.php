<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseCaseStudyScene extends Model
{
    protected $guarded = ['id', 'learning_item_id'];

    /** @return BelongsTo<CourseCaseStudyContent, $this> */
    public function content(): BelongsTo
    {
        return $this->belongsTo(CourseCaseStudyContent::class, 'learning_item_id', 'learning_item_id');
    }

    /** @return HasMany<CourseCaseStudyOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(CourseCaseStudyOption::class, 'scene_id')->orderBy('position');
    }

    /** @return HasMany<CourseCaseStudyDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(CourseCaseStudyDecision::class, 'scene_id');
    }
}

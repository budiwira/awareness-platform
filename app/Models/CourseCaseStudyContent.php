<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseCaseStudyContent extends Model
{
    protected $primaryKey = 'learning_item_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['instructions'];

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }

    /** @return HasMany<CourseCaseStudyScene, $this> */
    public function scenes(): HasMany
    {
        return $this->hasMany(CourseCaseStudyScene::class, 'learning_item_id')->orderBy('position');
    }
}

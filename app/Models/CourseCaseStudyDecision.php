<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseCaseStudyDecision extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'submission_id', 'scene_id', 'selected_option_id', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    /** @return BelongsTo<CourseCaseStudySubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(CourseCaseStudySubmission::class, 'submission_id');
    }

    /** @return BelongsTo<CourseCaseStudyScene, $this> */
    public function scene(): BelongsTo
    {
        return $this->belongsTo(CourseCaseStudyScene::class, 'scene_id');
    }

    /** @return BelongsTo<CourseCaseStudyOption, $this> */
    public function selectedOption(): BelongsTo
    {
        return $this->belongsTo(CourseCaseStudyOption::class, 'selected_option_id');
    }
}

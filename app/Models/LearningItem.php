<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LearningItem extends Model
{
    protected $fillable = [
        'type',
        'title',
        'position',
        'is_required',
        'estimated_duration_seconds',
    ];

    protected $casts = [
        'is_required' => 'boolean',
    ];

    /** @return BelongsTo<CourseModule, $this> */
    public function courseModule(): BelongsTo
    {
        return $this->belongsTo(CourseModule::class);
    }

    /** @return HasOne<ArticleContent, $this> */
    public function articleContent(): HasOne
    {
        return $this->hasOne(ArticleContent::class);
    }

    /** @return HasOne<VideoContent, $this> */
    public function videoContent(): HasOne
    {
        return $this->hasOne(VideoContent::class);
    }

    /** @return HasOne<QuizPlacement, $this> */
    public function quizPlacement(): HasOne
    {
        return $this->hasOne(QuizPlacement::class);
    }

    /** @return HasOne<CourseCaseStudyContent, $this> */
    public function caseStudyContent(): HasOne
    {
        return $this->hasOne(CourseCaseStudyContent::class);
    }

    /** @return HasMany<CourseCaseStudySubmission, $this> */
    public function caseStudySubmissions(): HasMany
    {
        return $this->hasMany(CourseCaseStudySubmission::class);
    }

    /** @return HasMany<CourseItemCompletion, $this> */
    public function completions(): HasMany
    {
        return $this->hasMany(CourseItemCompletion::class);
    }
}

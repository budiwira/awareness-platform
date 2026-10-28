<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read Collection<int, AwarenessTopic> $awarenessTopics
 * @property-read Collection<int, AwarenessAudience> $awarenessAudiences
 */
class CourseVersion extends Model
{
    protected $fillable = [
        'title',
        'description',
        'learning_objectives',
        'estimated_duration_minutes',
        'content_owner_id',
        'last_reviewed_on',
        'review_due_on',
    ];

    protected $casts = [
        'learning_objectives' => 'array',
        'published_at' => 'datetime',
        'last_reviewed_on' => 'date',
        'review_due_on' => 'date',
    ];

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function basedOnVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'based_on_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function contentOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'content_owner_id')->withTrashed();
    }

    /** @return HasMany<CourseVersionReference, $this> */
    public function governanceReferences(): HasMany
    {
        return $this->hasMany(CourseVersionReference::class)->orderBy('position');
    }

    /** @return HasMany<CourseModule, $this> */
    public function modules(): HasMany
    {
        return $this->hasMany(CourseModule::class)->orderBy('position');
    }

    /** @return BelongsToMany<AwarenessTopic, $this> */
    public function awarenessTopics(): BelongsToMany
    {
        return $this->belongsToMany(AwarenessTopic::class, 'course_version_awareness_topics')->withTimestamps();
    }

    /** @return BelongsToMany<AwarenessAudience, $this> */
    public function awarenessAudiences(): BelongsToMany
    {
        return $this->belongsToMany(AwarenessAudience::class, 'course_version_awareness_audiences')->withTimestamps();
    }

    /** @return HasMany<MediaAsset, $this> */
    public function mediaAssets(): HasMany
    {
        return $this->hasMany(MediaAsset::class);
    }

    /** @return HasMany<CourseAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(CourseAssignment::class);
    }
}

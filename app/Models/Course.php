<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Course extends Model
{
    protected $fillable = ['code'];

    protected $casts = [
        'next_version_number' => 'integer',
        'retired_at' => 'datetime',
    ];

    /** @return HasMany<CourseVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(CourseVersion::class);
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function currentDraftVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'current_draft_version_id');
    }

    /** @return BelongsTo<CourseVersion, $this> */
    public function currentPublishedVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'current_published_version_id');
    }

    /** @return BelongsToMany<Package, $this> */
    public function packages(): BelongsToMany
    {
        return $this->belongsToMany(Package::class, 'package_course')
            ->withPivot(['created_by', 'created_at']);
    }

    /** @return HasMany<CourseAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(CourseAssignment::class);
    }
}

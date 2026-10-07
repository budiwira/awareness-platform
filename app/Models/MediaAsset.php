<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaAsset extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'kind',
        'mime_type',
        'byte_size',
        'sha256',
        'original_filename',
    ];

    /** @return BelongsTo<CourseVersion, $this> */
    public function courseVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class);
    }
}

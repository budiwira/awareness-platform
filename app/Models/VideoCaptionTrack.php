<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class VideoCaptionTrack extends Model
{
    protected $fillable = [
        'language_code',
        'label',
        'source_type',
        'provider_track_id',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function setLanguageCodeAttribute(string $value): void
    {
        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $value) !== 1) {
            throw new InvalidArgumentException('Language code must use a bounded BCP-47-like format.');
        }

        $this->attributes['language_code'] = $value;
    }

    /** @return BelongsTo<VideoContent, $this> */
    public function videoContent(): BelongsTo
    {
        return $this->belongsTo(VideoContent::class, 'video_learning_item_id', 'learning_item_id');
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class);
    }
}

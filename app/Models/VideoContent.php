<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VideoContent extends Model
{
    protected $primaryKey = 'learning_item_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'source_type',
        'external_video_id',
        'duration_seconds',
    ];

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class);
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function posterMediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'poster_media_asset_id');
    }

    /** @return HasMany<VideoCaptionTrack, $this> */
    public function captionTracks(): HasMany
    {
        return $this->hasMany(VideoCaptionTrack::class, 'video_learning_item_id');
    }
}

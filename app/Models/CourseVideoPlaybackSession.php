<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseVideoPlaybackSession extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['id', 'tenant_id', 'course_assignment_id', 'learning_item_id'];

    protected $casts = [
        'is_credit_authoritative' => 'boolean',
        'last_sequence' => 'integer',
        'last_position_ms' => 'integer',
        'last_client_elapsed_ms' => 'integer',
        'last_server_received_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'course_assignment_id');
    }

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }
}

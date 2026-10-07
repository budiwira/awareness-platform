<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuizPlacement extends Model
{
    protected $primaryKey = 'learning_item_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'purpose',
        'base_attempt_limit',
        'learner_instructions',
    ];

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }

    /** @return BelongsTo<Quiz, $this> */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }
}

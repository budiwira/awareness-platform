<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $quiz_id
 * @property int $position
 * @property string $question
 * @property array $options
 * @property int $correct_index
 * @property string|null $explanation
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Quiz $quiz
 */
class QuizQuestion extends Model
{
    use HasFactory;

    protected $fillable = ['quiz_id', 'position', 'question', 'options', 'correct_index', 'explanation'];

    protected $casts = ['options' => 'array'];

    protected static function booted(): void
    {
        static::creating(function (QuizQuestion $question): void {
            if ($question->position === null && $question->quiz_id !== null) {
                $question->position = ((int) static::where('quiz_id', $question->quiz_id)->max('position')) + 1;
            }
        });
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }
}

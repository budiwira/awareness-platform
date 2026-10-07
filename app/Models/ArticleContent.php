<?php

namespace App\Models;

use App\Support\RichContentSanitizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArticleContent extends Model
{
    protected $primaryKey = 'learning_item_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['content_html'];

    public function setContentHtmlAttribute(string $value): void
    {
        $this->attributes['content_html'] = RichContentSanitizer::cleanCourseArticle($value);
    }

    /** @return BelongsTo<LearningItem, $this> */
    public function learningItem(): BelongsTo
    {
        return $this->belongsTo(LearningItem::class);
    }
}

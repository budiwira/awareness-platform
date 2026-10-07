<?php

use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function curriculumDraft(User $creator, ?string $code = null): array
{
    $course = Course::forceCreate([
        'code' => $code ?? 'curriculum-'.uniqid(),
        'created_by' => $creator->id,
    ]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Kurikulum Dasar',
        'learning_objectives' => ['Memahami risiko'],
        'created_by' => $creator->id,
    ]);
    $module = CourseModule::forceCreate([
        'course_version_id' => $version->id,
        'title' => 'Modul Dasar',
        'position' => 1,
    ]);

    return [$course, $version, $module];
}

function curriculumRejects(Closure $operation): void
{
    try {
        expect(fn () => DB::transaction(function () use ($operation): void {
            $operation();
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }))->toThrow(QueryException::class);
    } finally {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    }
}

function curriculumArticle(CourseModule $module, int $position = 1): LearningItem
{
    return DB::transaction(function () use ($module, $position): LearningItem {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel '.$position,
            'position' => $position,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $item->id,
            'content_html' => '<p>Konten aman.</p>',
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $item;
    });
}

function curriculumCourseQuiz(int $versionId, string $title = 'Course Quiz'): Quiz
{
    return Quiz::forceCreate([
        'training_module_id' => null,
        'course_version_id' => $versionId,
        'purpose' => null,
        'title' => $title,
        'passing_score' => 80,
        'duration_minutes' => 15,
        'is_active' => true,
    ]);
}

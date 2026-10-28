<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Models\VideoContent;
use App\Services\CourseAuthoringService;
use App\Services\CourseDraftService;
use App\Services\CoursePublicationService;
use App\Services\CourseRetirementService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery as MockeryFacade;

function courseHttpDraft(User $actor, string $code = 'http-course'): Course
{
    return app(CourseDraftService::class)->createCourse(
        $actor,
        'Course HTTP '.$code,
        'Deskripsi awal',
        ['Objektif awal'],
        30,
    );
}

function courseHttpModule(User $actor, Course $course, string $title = 'Modul Utama'): CourseModule
{
    return app(CourseAuthoringService::class)->createModule($actor, $course->fresh(), [
        'title' => $title,
        'description' => 'Deskripsi modul',
    ]);
}

function courseHttpArticle(User $actor, Course $course, CourseModule $module, string $title = 'Artikel Wajib'): LearningItem
{
    return app(CourseAuthoringService::class)->createLearningItem($actor, $course->fresh(), $module->id, [
        'type' => 'article',
        'title' => $title,
        'is_required' => true,
        'estimated_duration_seconds' => 60,
        'content_html' => '<p>Konten aman untuk Course.</p>',
    ]);
}

function courseHttpReady(User $actor, string $code): array
{
    $course = courseHttpDraft($actor, $code);
    attachCourseTestAwareness($course->currentDraftVersion);
    $module = courseHttpModule($actor, $course);
    $item = courseHttpArticle($actor, $course, $module);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    return [$course->fresh(), $course->fresh()->currentDraftVersion, $module, $item];
}

function courseHttpAsset(User $actor, Course $course, string $kind, string $key): MediaAsset
{
    return MediaAsset::query()->forceCreate([
        'course_version_id' => $course->fresh()->current_draft_version_id,
        'kind' => $kind,
        'storage_disk' => 'private',
        'storage_key' => $key,
        'mime_type' => $kind === 'video' ? 'video/mp4' : 'image/png',
        'byte_size' => 4,
        'sha256' => hash('sha256', 'test'),
        'original_filename' => basename($key),
        'created_by' => $actor->id,
    ]);
}

test('Course index and create expose only a safe paginated projection', function () {
    $platform = User::factory()->superAdmin()->create();

    $this->actingAs($platform)->post(route('platform.courses.store'), [
        'title' => 'Course Aman',
        'description' => 'Deskripsi',
        'learning_objectives' => ['Mengenali risiko'],
        'estimated_duration_minutes' => 45,
    ])->assertRedirect();

    $course = Course::query()->whereHas('versions', fn ($query) => $query->where('title', 'Course Aman'))->sole();
    expect($course->code)->toBe('crs-'.str_pad((string) $course->id, 6, '0', STR_PAD_LEFT));
    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.created',
        'subject_id' => (string) $course->id,
    ]);

    $this->actingAs($platform)->post(route('platform.courses.store'), [
        'title' => 'Duplikat',
    ])->assertRedirect();
    expect(Course::query()->whereHas('versions', fn ($query) => $query->where('title', 'Duplikat'))->sole()->code)
        ->not->toBe($course->code);

    $this->actingAs($platform)->post(route('platform.courses.store'), [
        'code' => 'client-controlled',
        'title' => 'Injection',
        'state' => 'published',
        'published_by' => $platform->id,
        'current_published_version_id' => 999,
    ])->assertSessionHasErrors(['code', 'state', 'published_by', 'current_published_version_id']);
    expect(Course::query()->where('code', 'client-controlled')->exists())->toBeFalse();

    $response = $this->actingAs($platform)->get(route('platform.courses.index', ['search' => 'Aman', 'status' => 'draft']));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Platform/Courses/Index')
        ->has('courses', 1)
        ->where('courses.0.id', $course->id)
        ->where('courses.0.code', $course->code)
        ->where('courses.0.title', 'Course Aman')
        ->where('courses.0.module_count', 0)
        ->where('courses.0.learning_item_count', 0)
        ->has('meta.total'));
    $response->assertDontSee('content_html')->assertDontSee('correct_index')->assertDontSee('storage_key');
});

test('overview update is current-draft scoped and lifecycle fields are rejected', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'overview-http');
    $draft = $course->currentDraftVersion;
    $originalCode = $course->code;

    $this->actingAs($platform)->get(route('platform.courses.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Overview')
            ->where('course.id', $course->id)
            ->where('course.draft.id', $draft->id)
            ->missing('course.draft.created_by')
            ->missing('course.draft.published_by'));

    $this->actingAs($platform)->patch(route('platform.courses.draft.update', $course), [
        'version_id' => $draft->id,
        'title' => 'Judul Baru',
        'description' => 'Deskripsi Baru',
        'learning_objectives' => ['Objektif Baru'],
        'estimated_duration_minutes' => 50,
    ])->assertRedirect();
    expect($draft->fresh()->title)->toBe('Judul Baru')
        ->and($course->fresh()->code)->toBe($originalCode);

    $this->actingAs($platform)->patch(route('platform.courses.draft.update', $course), [
        'version_id' => $draft->id + 999,
        'title' => 'Tidak Boleh',
    ])->assertSessionHasErrors('version_id');

    $this->actingAs($platform)->patch(route('platform.courses.draft.update', $course), [
        'version_id' => $draft->id,
        'title' => 'Injection',
        'state' => 'published',
        'course_id' => 999,
    ])->assertSessionHasErrors(['state', 'course_id']);
});

test('module CRUD appends deterministically, normalizes deletion, and rejects cross-Course IDs', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'module-http');
    $foreign = courseHttpDraft($platform, 'module-foreign');
    $foreignModule = courseHttpModule($platform, $foreign, 'Asing');

    $this->actingAs($platform)->post(route('platform.courses.modules.store', $course), [
        'title' => 'Modul Satu',
        'description' => 'Pertama',
    ])->assertRedirect();
    $this->actingAs($platform)->post(route('platform.courses.modules.store', $course), [
        'title' => 'Modul Dua',
    ])->assertRedirect();

    $modules = $course->fresh()->currentDraftVersion->modules;
    expect($modules->pluck('position')->all())->toBe([1, 2]);

    $this->actingAs($platform)->patch(route('platform.courses.modules.update', [$course, $modules[0]->id]), [
        'title' => 'Modul Diperbarui',
        'description' => null,
    ])->assertRedirect();
    expect($modules[0]->fresh()->title)->toBe('Modul Diperbarui');

    $this->actingAs($platform)->patch(route('platform.courses.modules.update', [$course, $foreignModule->id]), [
        'title' => 'IDOR',
    ])->assertNotFound();
    expect($foreignModule->fresh()->title)->toBe('Asing');

    $this->actingAs($platform)->delete(route('platform.courses.modules.destroy', [$course, $modules[0]->id]))->assertRedirect();
    expect($modules[1]->fresh()->position)->toBe(1);
});

test('module reorder accepts exact membership and rejects duplicate missing and foreign IDs', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'module-reorder-http');
    $first = courseHttpModule($platform, $course, 'Satu');
    $second = courseHttpModule($platform, $course, 'Dua');
    $foreignCourse = courseHttpDraft($platform, 'module-reorder-foreign');
    $foreign = courseHttpModule($platform, $foreignCourse, 'Asing');

    $this->actingAs($platform)->put(route('platform.courses.modules.reorder', $course), [
        'module_ids' => [$second->id, $first->id],
    ])->assertRedirect();
    expect($course->fresh()->currentDraftVersion->modules()->pluck('id')->all())->toBe([$second->id, $first->id]);

    $this->actingAs($platform)->put(route('platform.courses.modules.reorder', $course), [
        'module_ids' => [$first->id, $first->id],
    ])->assertSessionHasErrors('module_ids');
    $this->actingAs($platform)->put(route('platform.courses.modules.reorder', $course), [
        'module_ids' => [$first->id],
    ])->assertSessionHasErrors('module_ids');
    $this->actingAs($platform)->put(route('platform.courses.modules.reorder', $course), [
        'module_ids' => [$first->id, $foreign->id],
    ])->assertSessionHasErrors('module_ids');
});

test('curriculum reorder resolves authoritative parents inside the ordering transaction', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'ordering-boundary-http');
    $firstModule = courseHttpModule($platform, $course, 'Satu');
    $secondModule = courseHttpModule($platform, $course, 'Dua');
    $firstItem = courseHttpArticle($platform, $course, $firstModule, 'Artikel Satu');
    $secondItem = courseHttpArticle($platform, $course, $firstModule, 'Artikel Dua');

    $authoring = MockeryFacade::mock(CourseAuthoringService::class)->makePartial();
    $authoring->shouldNotReceive('currentDraft');
    $authoring->shouldNotReceive('draftModule');
    $this->app->instance(CourseAuthoringService::class, $authoring);

    $this->actingAs($platform)->put(route('platform.courses.modules.reorder', $course), [
        'module_ids' => [$secondModule->id, $firstModule->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->actingAs($platform)->put(route('platform.courses.items.reorder', [$course, $firstModule->id]), [
        'learning_item_ids' => [$secondItem->id, $firstItem->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($course->fresh()->currentDraftVersion->modules()->pluck('id')->all())
        ->toBe([$secondModule->id, $firstModule->id])
        ->and($firstModule->learningItems()->pluck('id')->all())
        ->toBe([$secondItem->id, $firstItem->id]);
});

test('retired Course rejects curriculum reorder over HTTP without changing positions', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'ordering-retired-http');
    $firstModule = courseHttpModule($platform, $course, 'Satu');
    $secondModule = courseHttpModule($platform, $course, 'Dua');
    $firstItem = courseHttpArticle($platform, $course, $firstModule, 'Artikel Satu');
    $secondItem = courseHttpArticle($platform, $course, $firstModule, 'Artikel Dua');
    app(CourseRetirementService::class)->retire($platform, $course, 'Course ditutup.');

    $this->actingAs($platform)->put(route('platform.courses.modules.reorder', $course), [
        'module_ids' => [$secondModule->id, $firstModule->id],
    ])->assertRedirect()->assertSessionHasErrors('course_id');

    $this->actingAs($platform)->put(route('platform.courses.items.reorder', [$course, $firstModule->id]), [
        'learning_item_ids' => [$secondItem->id, $firstItem->id],
    ])->assertRedirect()->assertSessionHasErrors('course_id');

    expect($course->fresh()->currentDraftVersion->modules()->pluck('id')->all())
        ->toBe([$firstModule->id, $secondModule->id])
        ->and($firstModule->learningItems()->pluck('id')->all())
        ->toBe([$firstItem->id, $secondItem->id]);
});

test('article authoring is atomic sanitized version-scoped reorderable and deletable', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'article-http');
    $module = courseHttpModule($platform, $course);

    $this->actingAs($platform)->post(route('platform.courses.items.store', [$course, $module->id]), [
        'type' => 'article',
        'title' => 'Artikel Aman',
        'is_required' => true,
        'estimated_duration_seconds' => 90,
        'content_html' => '<p>Aman</p><script>alert(1)</script><img src="https://evil.test/x.png">',
    ])->assertRedirect();

    $first = $module->learningItems()->firstOrFail();
    expect($first->type)->toBe('article')
        ->and(ArticleContent::query()->whereKey($first->id)->count())->toBe(1)
        ->and(ArticleContent::query()->findOrFail($first->id)->content_html)->not->toContain('script', 'evil.test');

    $second = courseHttpArticle($platform, $course, $module, 'Artikel Kedua');
    $this->actingAs($platform)->put(route('platform.courses.items.reorder', [$course, $module->id]), [
        'learning_item_ids' => [$second->id, $first->id],
    ])->assertRedirect();
    expect($module->learningItems()->pluck('id')->all())->toBe([$second->id, $first->id]);

    $this->actingAs($platform)->patch(route('platform.courses.items.article.update', [$course, $module->id, $first->id]), [
        'title' => 'Artikel Baru',
        'is_required' => false,
        'estimated_duration_seconds' => null,
        'content_html' => '<p>Konten diperbarui.</p><iframe src="https://evil.test"></iframe>',
    ])->assertRedirect();
    expect($first->fresh()->title)->toBe('Artikel Baru')
        ->and(ArticleContent::query()->findOrFail($first->id)->content_html)->not->toContain('iframe');

    $foreign = courseHttpDraft($platform, 'article-media-foreign');
    $foreignAsset = courseHttpAsset($platform, $foreign, 'image', 'course-media/foreign.png');
    $this->actingAs($platform)->patch(route('platform.courses.items.article.update', [$course, $module->id, $first->id]), [
        'title' => 'Cross media',
        'is_required' => true,
        'content_html' => '<p>Uji</p><img src="/course-media/'.$foreignAsset->id.'">',
    ])->assertSessionHasErrors('content_html');

    $ownAsset = courseHttpAsset($platform, $course, 'image', 'course-media/without-alt.png');
    $this->actingAs($platform)->patch(route('platform.courses.items.article.update', [$course, $module->id, $first->id]), [
        'title' => 'Alt wajib',
        'is_required' => true,
        'content_html' => '<figure><img src="/course-media/'.$ownAsset->id.'" alt=""></figure>',
    ])->assertSessionHasErrors('content_html');

    $this->actingAs($platform)->delete(route('platform.courses.items.destroy', [$course, $module->id, $first->id]))->assertRedirect();
    expect(LearningItem::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and($second->fresh()->position)->toBe(1);
});

test('video authoring accepts normalized provider IDs and rejects URLs embeds and wrong-version private media', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'video-http');
    $module = courseHttpModule($platform, $course);

    $this->actingAs($platform)->post(route('platform.courses.items.store', [$course, $module->id]), [
        'type' => 'video',
        'title' => 'Video Eksternal',
        'is_required' => false,
        'source_type' => 'youtube',
        'external_video_id' => ' AbCdEf_123 ',
        'duration_seconds' => 120,
    ])->assertRedirect();
    $item = $module->learningItems()->firstOrFail();
    expect(VideoContent::query()->findOrFail($item->id)->external_video_id)->toBe('AbCdEf_123');

    $this->actingAs($platform)->patch(route('platform.courses.items.video.update', [$course, $module->id, $item->id]), [
        'title' => 'Video Vimeo',
        'is_required' => false,
        'source_type' => 'vimeo',
        'external_video_id' => '123456789',
        'duration_seconds' => 150,
    ])->assertRedirect();
    expect(VideoContent::query()->findOrFail($item->id)->source_type)->toBe('vimeo')
        ->and(VideoContent::query()->findOrFail($item->id)->external_video_id)->toBe('123456789');

    $this->actingAs($platform)->post(route('platform.courses.items.store', [$course, $module->id]), [
        'type' => 'video',
        'title' => 'URL Terlarang',
        'is_required' => false,
        'source_type' => 'youtube',
        'external_video_id' => 'https://youtube.com/watch?v=abc',
        'duration_seconds' => 120,
        'url' => 'https://youtube.com/watch?v=abc',
        'embed_html' => '<iframe></iframe>',
    ])->assertSessionHasErrors(['external_video_id', 'url', 'embed_html']);

    $foreign = courseHttpDraft($platform, 'video-media-foreign');
    $foreignAsset = courseHttpAsset($platform, $foreign, 'video', 'course-media/foreign.mp4');
    $this->actingAs($platform)->post(route('platform.courses.items.store', [$course, $module->id]), [
        'type' => 'video',
        'title' => 'Video Privat Asing',
        'is_required' => true,
        'source_type' => 'private',
        'media_asset_id' => $foreignAsset->id,
        'duration_seconds' => 120,
    ])->assertSessionHasErrors('media_asset_id');
});

test('contextual Course Quiz and Questions are authorable without legacy ownership', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'quiz-http');
    $module = courseHttpModule($platform, $course);

    $this->actingAs($platform)->post(route('platform.courses.items.store', [$course, $module->id]), [
        'type' => 'quiz',
        'title' => 'Quiz Kontekstual',
        'is_required' => true,
        'purpose' => 'knowledge_check',
        'base_attempt_limit' => 3,
        'passing_score' => 80,
        'duration_minutes' => 15,
        'learner_instructions' => 'Pilih jawaban terbaik.',
    ])->assertRedirect();

    $item = $module->learningItems()->firstOrFail();
    $placement = QuizPlacement::query()->whereKey($item->id)->firstOrFail();
    $quiz = Quiz::query()->findOrFail($placement->quiz_id);
    expect($item->type)->toBe('quiz')
        ->and($item->title)->toBe('Quiz Kontekstual')
        ->and($quiz->title)->toBe('Quiz Kontekstual')
        ->and($quiz->course_version_id)->toBe($course->fresh()->current_draft_version_id)
        ->and($quiz->training_module_id)->toBeNull()
        ->and($quiz->purpose)->toBeNull()
        ->and($placement->purpose)->toBe('knowledge_check');

    $this->actingAs($platform)->patch(route('platform.courses.items.quiz.update', [$course, $module->id, $item->id]), [
        'title' => 'Quiz Baru',
        'is_required' => true,
        'purpose' => 'posttest',
        'base_attempt_limit' => 4,
        'passing_score' => 85,
        'duration_minutes' => 20,
        'learner_instructions' => 'Kerjakan mandiri.',
    ])->assertRedirect();
    expect($item->fresh()->title)->toBe('Quiz Baru')
        ->and($quiz->fresh()->title)->toBe('Quiz Baru')
        ->and($placement->fresh()->purpose)->toBe('posttest')
        ->and($placement->fresh()->base_attempt_limit)->toBe(4);

    $this->actingAs($platform)->patch(route('platform.courses.items.quiz.update', [$course, $module->id, $item->id]), [
        'type' => 'article',
        'title' => 'Tipe Tidak Boleh Berubah',
        'is_required' => true,
        'purpose' => 'posttest',
        'base_attempt_limit' => 0,
        'quiz_title' => 'Tidak Valid',
        'passing_score' => 85,
    ])->assertSessionHasErrors(['type', 'base_attempt_limit', 'quiz_title']);
    expect($item->fresh()->type)->toBe('quiz');

    $this->actingAs($platform)->post(route('platform.courses.questions.store', [$course, $module->id, $item->id]), [
        'question' => 'Apa tindakan pertama?',
        'options' => ['Laporkan', 'Abaikan'],
        'correct_index' => 0,
        'explanation' => 'Pelaporan mempercepat respons.',
    ])->assertRedirect();
    $first = $quiz->questions()->firstOrFail();

    $this->actingAs($platform)->post(route('platform.courses.questions.store', [$course, $module->id, $item->id]), [
        'question' => 'Apa tindakan kedua?',
        'options' => ['Verifikasi', 'Sebarkan'],
        'correct_index' => 0,
    ])->assertRedirect();
    $second = $quiz->questions()->whereKeyNot($first->id)->firstOrFail();
    expect($quiz->questions()->pluck('position')->all())->toBe([1, 2]);

    $this->actingAs($platform)->patch(route('platform.courses.questions.update', [$course, $module->id, $item->id, $first->id]), [
        'question' => 'Pertanyaan diperbarui?',
        'options' => ['Benar', 'Salah'],
        'correct_index' => 1,
        'explanation' => null,
    ])->assertRedirect();
    expect($first->fresh()->correct_index)->toBe(1);

    $this->actingAs($platform)->post(route('platform.courses.questions.store', [$course, $module->id, $item->id]), [
        'question' => 'Tidak valid?',
        'options' => ['A', 'B'],
        'correct_index' => 2,
    ])->assertSessionHasErrors('correct_index');

    $this->actingAs($platform)->put(route('platform.courses.questions.reorder', [$course, $module->id, $item->id]), [
        'question_ids' => [$second->id, $first->id],
    ])->assertRedirect();
    expect($quiz->questions()->pluck('id')->all())->toBe([$second->id, $first->id]);

    $this->actingAs($platform)->delete(route('platform.courses.questions.destroy', [$course, $module->id, $item->id, $first->id]))->assertRedirect();
    expect($second->fresh()->position)->toBe(1);

    $this->actingAs($platform)->delete(route('platform.courses.items.destroy', [$course, $module->id, $item->id]))->assertRedirect();
    expect(LearningItem::query()->whereKey($item->id)->exists())->toBeFalse()
        ->and(QuizPlacement::query()->whereKey($item->id)->exists())->toBeFalse()
        ->and(Quiz::query()->whereKey($quiz->id)->exists())->toBeFalse();
});

test('Learning Item reorder rejects duplicate missing and foreign siblings', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'item-reorder-http');
    $module = courseHttpModule($platform, $course);
    $first = courseHttpArticle($platform, $course, $module, 'Satu');
    $second = courseHttpArticle($platform, $course, $module, 'Dua');
    $foreignCourse = courseHttpDraft($platform, 'item-reorder-foreign');
    $foreignModule = courseHttpModule($platform, $foreignCourse);
    $foreign = courseHttpArticle($platform, $foreignCourse, $foreignModule, 'Asing');

    $this->actingAs($platform)->put(route('platform.courses.items.reorder', [$course, $module->id]), [
        'learning_item_ids' => [$first->id, $first->id],
    ])->assertSessionHasErrors('learning_item_ids');
    $this->actingAs($platform)->put(route('platform.courses.items.reorder', [$course, $module->id]), [
        'learning_item_ids' => [$first->id],
    ])->assertSessionHasErrors('learning_item_ids');
    $this->actingAs($platform)->put(route('platform.courses.items.reorder', [$course, $module->id]), [
        'learning_item_ids' => [$first->id, $foreign->id],
    ])->assertSessionHasErrors('learning_item_ids');

    expect($module->learningItems()->pluck('id')->all())->toBe([$first->id, $second->id]);
});

test('nested item and question mismatches are rejected without mutation', function () {
    $platform = User::factory()->superAdmin()->create();
    $courseA = courseHttpDraft($platform, 'idor-a');
    $moduleA = courseHttpModule($platform, $courseA);
    $courseB = courseHttpDraft($platform, 'idor-b');
    $moduleB = courseHttpModule($platform, $courseB);
    $itemB = app(CourseAuthoringService::class)->createLearningItem($platform, $courseB, $moduleB->id, [
        'type' => 'quiz', 'title' => 'Quiz B', 'is_required' => true, 'estimated_duration_seconds' => 60,
        'purpose' => 'module_quiz', 'base_attempt_limit' => 2, 'passing_score' => 70,
    ]);
    $questionB = app(CourseAuthoringService::class)->createQuestion($platform, $courseB, $moduleB->id, $itemB->id, [
        'question' => 'Pertanyaan B', 'options' => ['A', 'B'], 'correct_index' => 0,
    ]);

    $this->actingAs($platform)->patch(route('platform.courses.items.quiz.update', [$courseA, $moduleA->id, $itemB->id]), [
        'title' => 'IDOR', 'is_required' => true, 'purpose' => 'pretest', 'base_attempt_limit' => 1,
        'passing_score' => 10,
    ])->assertNotFound();

    $this->actingAs($platform)->patch(route('platform.courses.questions.update', [$courseB, $moduleB->id, $itemB->id, $questionB->id + 999]), [
        'question' => 'IDOR', 'options' => ['A', 'B'], 'correct_index' => 0,
    ])->assertNotFound();
    expect($questionB->fresh()->question)->toBe('Pertanyaan B');
});

test('readiness and curriculum projections are explicit and confidentiality scoped', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'projection-http');

    $this->actingAs($platform)->get(route('platform.courses.readiness', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Readiness')
            ->where('readiness.ready', false)
            ->has('readiness.blocking_errors')
            ->has('readiness.warnings'));

    $module = courseHttpModule($platform, $course);
    $item = app(CourseAuthoringService::class)->createLearningItem($platform, $course, $module->id, [
        'type' => 'quiz', 'title' => 'Quiz', 'is_required' => true, 'estimated_duration_seconds' => 60,
        'purpose' => 'posttest', 'base_attempt_limit' => 2, 'passing_score' => 70,
    ]);
    app(CourseAuthoringService::class)->createQuestion($platform, $course, $module->id, $item->id, [
        'question' => 'Rahasia?', 'options' => ['Benar', 'Salah'], 'correct_index' => 0, 'explanation' => 'Penjelasan rahasia',
    ]);

    $this->actingAs($platform)->get(route('platform.courses.show', $course))
        ->assertOk()->assertDontSee('correct_index')->assertDontSee('Penjelasan rahasia')->assertDontSee('storage_key');
    $this->actingAs($platform)->get(route('platform.courses.index'))
        ->assertOk()->assertDontSee('correct_index')->assertDontSee('Penjelasan rahasia')->assertDontSee('storage_key');

    $this->actingAs($platform)->get(route('platform.courses.curriculum.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Curriculum')
            ->where('curriculum.modules.0.items.0.quiz.questions.0.correct_index', 0)
            ->missing('curriculum.modules.0.items.0.quiz.storage_key'));
});

test('publish maps blocked readiness safely, succeeds, retries idempotently, and published descendants stay immutable', function () {
    $platform = User::factory()->superAdmin()->create();
    $blocked = courseHttpDraft($platform, 'publish-blocked-http');
    $blockedVersion = $blocked->currentDraftVersion;

    $this->actingAs($platform)->post(route('platform.courses.publish', $blocked), [
        'version_id' => $blockedVersion->id,
    ])->assertSessionHasErrors('readiness');
    expect($blockedVersion->fresh()->state)->toBe('draft');

    $foreign = courseHttpDraft($platform, 'publish-stale-http');
    $this->actingAs($platform)->post(route('platform.courses.publish', $blocked), [
        'version_id' => $foreign->current_draft_version_id,
    ])->assertSessionHasErrors('version_id');

    [$course, $version, $module] = courseHttpReady($platform, 'publish-ready-http');
    $this->actingAs($platform)->post(route('platform.courses.publish', $course), [
        'version_id' => $version->id,
    ])->assertRedirect();
    expect($version->fresh()->state)->toBe('published');

    $this->actingAs($platform)->post(route('platform.courses.publish', $course), [
        'version_id' => $version->id,
    ])->assertRedirect();
    expect(DB::table('audit_logs')->where('action', 'course.published')->where('subject_id', (string) $version->id)->count())->toBe(1);

    $this->actingAs($platform)->patch(route('platform.courses.modules.update', [$course, $module->id]), [
        'title' => 'Mutasi Terlarang',
    ])->assertSessionHasErrors('version_id');

    $this->actingAs($platform)->post(route('platform.courses.publish', $course), [
        'version_id' => $version->id,
        'published_at' => now()->subYear()->toIso8601String(),
    ])->assertSessionHasErrors('published_at');

    expect(fn () => $module->fresh()->update(['title' => 'Bypass Controller']))->toThrow(QueryException::class);
});

test('published Course rejects Module Article Video Quiz Question and reorder mutations', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'published-mutations-http');
    $module = courseHttpModule($platform, $course);
    $article = courseHttpArticle($platform, $course, $module);
    $video = app(CourseAuthoringService::class)->createLearningItem($platform, $course, $module->id, [
        'type' => 'video', 'title' => 'Video', 'is_required' => false, 'estimated_duration_seconds' => 60,
        'source_type' => 'youtube', 'external_video_id' => 'AbCdEf123', 'duration_seconds' => 60,
    ]);
    $quizItem = app(CourseAuthoringService::class)->createLearningItem($platform, $course, $module->id, [
        'type' => 'quiz', 'title' => 'Quiz', 'is_required' => false, 'estimated_duration_seconds' => 60,
        'purpose' => 'knowledge_check', 'base_attempt_limit' => 1, 'passing_score' => 70,
    ]);
    $question = app(CourseAuthoringService::class)->createQuestion($platform, $course, $module->id, $quizItem->id, [
        'question' => 'Pertanyaan', 'options' => ['A', 'B'], 'correct_index' => 0,
    ]);
    attachCourseTestAwareness($course->fresh()->currentDraftVersion);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    app(CoursePublicationService::class)->publish($platform, $course, $course->fresh()->currentDraftVersion);

    $requests = [
        fn () => $this->post(route('platform.courses.modules.store', $course), ['title' => 'Baru']),
        fn () => $this->patch(route('platform.courses.modules.update', [$course, $module->id]), ['title' => 'Ubah']),
        fn () => $this->delete(route('platform.courses.modules.destroy', [$course, $module->id])),
        fn () => $this->put(route('platform.courses.modules.reorder', $course), ['module_ids' => [$module->id]]),
        fn () => $this->post(route('platform.courses.items.store', [$course, $module->id]), [
            'type' => 'article', 'title' => 'Baru', 'is_required' => true, 'content_html' => '<p>Baru</p>',
        ]),
        fn () => $this->patch(route('platform.courses.items.article.update', [$course, $module->id, $article->id]), [
            'title' => 'Ubah', 'is_required' => true, 'content_html' => '<p>Ubah</p>',
        ]),
        fn () => $this->patch(route('platform.courses.items.video.update', [$course, $module->id, $video->id]), [
            'title' => 'Ubah', 'is_required' => false, 'source_type' => 'youtube',
            'external_video_id' => 'ZyXwVu987', 'duration_seconds' => 90,
        ]),
        fn () => $this->patch(route('platform.courses.items.quiz.update', [$course, $module->id, $quizItem->id]), [
            'title' => 'Ubah', 'is_required' => false, 'purpose' => 'posttest', 'base_attempt_limit' => 2,
            'passing_score' => 80,
        ]),
        fn () => $this->delete(route('platform.courses.items.destroy', [$course, $module->id, $article->id])),
        fn () => $this->put(route('platform.courses.items.reorder', [$course, $module->id]), [
            'learning_item_ids' => [$article->id, $video->id, $quizItem->id],
        ]),
        fn () => $this->post(route('platform.courses.questions.store', [$course, $module->id, $quizItem->id]), [
            'question' => 'Baru', 'options' => ['A', 'B'], 'correct_index' => 0,
        ]),
        fn () => $this->patch(route('platform.courses.questions.update', [$course, $module->id, $quizItem->id, $question->id]), [
            'question' => 'Ubah', 'options' => ['A', 'B'], 'correct_index' => 1,
        ]),
        fn () => $this->delete(route('platform.courses.questions.destroy', [$course, $module->id, $quizItem->id, $question->id])),
        fn () => $this->put(route('platform.courses.questions.reorder', [$course, $module->id, $quizItem->id]), [
            'question_ids' => [$question->id],
        ]),
    ];

    $this->actingAs($platform);
    foreach ($requests as $makeRequest) {
        $makeRequest()->assertSessionHasErrors('version_id');
    }

    expect($article->fresh()->title)->toBe('Artikel Wajib')
        ->and($video->fresh()->title)->toBe('Video')
        ->and($quizItem->fresh()->title)->toBe('Quiz')
        ->and($question->fresh()->question)->toBe('Pertanyaan');
});

test('edit published creates one deep-cloned draft and reuses it on retry', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = courseHttpReady($platform, 'edit-published-http');
    app(CoursePublicationService::class)->publish($platform, $course, $version);

    $this->actingAs($platform)->post(route('platform.courses.draft.store', $course))->assertRedirect();
    $firstDraftId = $course->fresh()->current_draft_version_id;
    $this->actingAs($platform)->post(route('platform.courses.draft.store', $course))->assertRedirect();

    expect($firstDraftId)->not->toBeNull()
        ->and($course->fresh()->current_draft_version_id)->toBe($firstDraftId)
        ->and($course->versions()->count())->toBe(2)
        ->and($course->versions()->findOrFail($firstDraftId)->based_on_version_id)->toBe($version->id);
});

test('published-only Builder pages remain readable and Settings exposes only real metadata', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = courseHttpReady($platform, 'published-builder-readonly');
    app(CoursePublicationService::class)->publish($platform, $course, $version);

    $this->actingAs($platform)->get(route('platform.courses.curriculum.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Curriculum')
            ->where('course.draft', null)
            ->where('course.published.id', $version->id)
            ->where('curriculum.version.state', 'published'));

    $this->actingAs($platform)->get(route('platform.courses.settings', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Settings')
            ->where('course.code', $course->code)
            ->where('course.draft', null)
            ->where('course.published.id', $version->id)
            ->missing('course.certificate_enabled')
            ->missing('course.price'));

    $this->actingAs($platform)->get(route('platform.courses.readiness', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Readiness')
            ->where('course.draft_version_id', null)
            ->where('readiness', null));
});

test('Published index filter includes a Course that also has a newer draft', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = courseHttpReady($platform, 'published-with-draft-filter');
    app(CoursePublicationService::class)->publish($platform, $course, $version);
    app(CourseDraftService::class)->getOrCreateDraft($platform, $course->fresh());

    $this->actingAs($platform)->get(route('platform.courses.index', ['status' => 'published']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('courses', 1)
            ->where('courses.0.id', $course->id)
            ->where('courses.0.published.id', $version->id)
            ->where('courses.0.draft.version_number', 2));
});

test('Settings denies Tenant Admin Learner and inactive Platform Admin', function (string $actorType) {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'settings-denial-'.$actorType);
    $actor = match ($actorType) {
        'tenant_admin' => User::factory()->tenantAdmin()->create(),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        'inactive_platform' => User::factory()->superAdmin()->create(['is_active' => false]),
    };

    expect($this->actingAs($actor)->get(route('platform.courses.settings', $course))->getStatusCode())
        ->toBeIn([403, 404]);
})->with(['tenant_admin', 'learner', 'inactive_platform']);

test('Package Course entitlement HTTP is idempotent and leaves legacy package modules untouched', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = courseHttpReady($platform, 'entitlement-http');
    app(CoursePublicationService::class)->publish($platform, $course, $version);
    $package = Package::query()->create([
        'name' => 'Package HTTP', 'slug' => 'package-http', 'price_monthly' => 0,
        'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    $legacyCount = DB::table('package_module')->count();

    $this->actingAs($platform)->post(route('platform.packages.courses.store', [$package, $course]))->assertRedirect();
    $this->actingAs($platform)->post(route('platform.packages.courses.store', [$package, $course]))->assertRedirect();
    expect(DB::table('package_course')->where('package_id', $package->id)->where('course_id', $course->id)->count())->toBe(1)
        ->and(DB::table('package_module')->count())->toBe($legacyCount);

    $this->actingAs($platform)->delete(route('platform.packages.courses.destroy', [$package, $course]))->assertRedirect();
    expect(DB::table('package_course')->where('package_id', $package->id)->where('course_id', $course->id)->exists())->toBeFalse()
        ->and(Course::query()->whereKey($course->id)->exists())->toBeTrue();
});

test('Package Course entitlement HTTP rejects a draft-only Course without side effects', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'draft-entitlement-http');
    $package = Package::query()->create([
        'name' => 'Draft Package', 'slug' => 'draft-package', 'price_monthly' => 0,
        'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true,
    ]);

    $this->actingAs($platform)
        ->post(route('platform.packages.courses.store', [$package, $course]))
        ->assertSessionHasErrors('course');

    $this->assertDatabaseMissing('package_course', [
        'package_id' => $package->id,
        'course_id' => $course->id,
    ]);
});

test('Tenant Admin Learner and inactive Platform Admin are denied across every Course authoring endpoint', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = courseHttpDraft($platform, 'role-denial-http');
    $module = courseHttpModule($platform, $course);
    $item = app(CourseAuthoringService::class)->createLearningItem($platform, $course, $module->id, [
        'type' => 'quiz', 'title' => 'Quiz', 'is_required' => true, 'estimated_duration_seconds' => 60,
        'purpose' => 'module_quiz', 'base_attempt_limit' => 1, 'passing_score' => 70,
    ]);
    $question = app(CourseAuthoringService::class)->createQuestion($platform, $course, $module->id, $item->id, [
        'question' => 'Pertanyaan', 'options' => ['A', 'B'], 'correct_index' => 0,
    ]);
    $package = Package::query()->create([
        'name' => 'Role Package', 'slug' => 'role-package', 'price_monthly' => 0,
        'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true,
    ]);

    $actors = [
        User::factory()->tenantAdmin()->create(),
        User::factory()->create(['role' => UserRole::User]),
        User::factory()->superAdmin()->create(['is_active' => false]),
    ];

    foreach ($actors as $actor) {
        $this->actingAs($actor);
        $requests = [
            fn () => $this->get(route('platform.courses.index')),
            fn () => $this->post(route('platform.courses.store'), []),
            fn () => $this->get(route('platform.courses.show', $course)),
            fn () => $this->post(route('platform.courses.draft.store', $course)),
            fn () => $this->patch(route('platform.courses.draft.update', $course), []),
            fn () => $this->get(route('platform.courses.readiness', $course)),
            fn () => $this->post(route('platform.courses.publish', $course), []),
            fn () => $this->get(route('platform.courses.curriculum.show', $course)),
            fn () => $this->post(route('platform.courses.modules.store', $course), []),
            fn () => $this->put(route('platform.courses.modules.reorder', $course), []),
            fn () => $this->patch(route('platform.courses.modules.update', [$course, $module->id]), []),
            fn () => $this->delete(route('platform.courses.modules.destroy', [$course, $module->id])),
            fn () => $this->post(route('platform.courses.items.store', [$course, $module->id]), []),
            fn () => $this->put(route('platform.courses.items.reorder', [$course, $module->id]), []),
            fn () => $this->patch(route('platform.courses.items.article.update', [$course, $module->id, $item->id]), []),
            fn () => $this->patch(route('platform.courses.items.video.update', [$course, $module->id, $item->id]), []),
            fn () => $this->patch(route('platform.courses.items.quiz.update', [$course, $module->id, $item->id]), []),
            fn () => $this->delete(route('platform.courses.items.destroy', [$course, $module->id, $item->id])),
            fn () => $this->post(route('platform.courses.questions.store', [$course, $module->id, $item->id]), []),
            fn () => $this->put(route('platform.courses.questions.reorder', [$course, $module->id, $item->id]), []),
            fn () => $this->patch(route('platform.courses.questions.update', [$course, $module->id, $item->id, $question->id]), []),
            fn () => $this->delete(route('platform.courses.questions.destroy', [$course, $module->id, $item->id, $question->id])),
            fn () => $this->post(route('platform.packages.courses.store', [$package, $course])),
            fn () => $this->delete(route('platform.packages.courses.destroy', [$package, $course])),
        ];

        foreach ($requests as $makeRequest) {
            expect($makeRequest()->getStatusCode())->toBeIn([403, 404]);
        }
    }
});

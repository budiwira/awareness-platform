<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\CaseParticipation;
use App\Models\CaseScene;
use App\Models\CaseStudy;
use App\Models\Course;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserFeatureAccess;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Services\CourseAssignmentService;
use App\Services\CourseDraftService;
use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CourseE2eFixture extends Command
{
    protected $signature = 'course:e2e-fixture
        {--capture-preview-baseline : Capture learner runtime counts immediately before Preview}
        {--verify-preview : Verify Preview left learner runtime counts unchanged}';

    protected $description = 'Create deterministic Course browser fixtures in awareness_e2e only';

    public function handle(DestructiveDatabaseGuard $databaseGuard): int
    {
        try {
            $databaseGuard->assertApproved('awareness_e2e');
        } catch (DatabaseSafetyException $exception) {
            $this->error("Safety refusal: {$exception->getMessage()}");

            return static::FAILURE;
        }

        $database = config('database.connections.'.config('database.default').'.database');
        if (! app()->environment('e2e') || $database !== 'awareness_e2e') {
            $this->error("Safety refusal: Course E2E fixture requires APP_ENV=e2e and DB_DATABASE=awareness_e2e (received {$database}).");

            return static::FAILURE;
        }

        // Seed through the owner connection; the Playwright web server uses
        // awareness_app separately and therefore proves runtime RLS behavior.
        DB::setDefaultConnection('pgsql_owner');

        if ($this->option('capture-preview-baseline')) {
            return $this->capturePreviewCounts();
        }

        if ($this->option('verify-preview')) {
            return $this->verifyPreviewCounts();
        }

        $tenant = Tenant::where('slug', 'e2e')->sole();
        $admin = User::where('email', 'admin@e2e.local')->sole();
        $platform = User::where('email', 'superadmin@platform.local')->sole();
        $learner = User::updateOrCreate(
            ['email' => 'course-learner@e2e.local'],
            ['name' => 'E2E Course Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $existingLearner = User::updateOrCreate(
            ['email' => 'course-existing@e2e.local'],
            ['name' => 'E2E Existing Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $caseLearner = User::updateOrCreate(
            ['email' => 'course-case-learner@e2e.local'],
            ['name' => 'E2E Case Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $caseUnknownLearner = User::updateOrCreate(
            ['email' => 'course-case-unknown@e2e.local'],
            ['name' => 'E2E Case Unknown Outcome', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $caseSequentialLearner = User::updateOrCreate(
            ['email' => 'course-case-sequential@e2e.local'],
            ['name' => 'E2E Case Sequential Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $legacyInProgressLearner = User::updateOrCreate(
            ['email' => 'legacy-in-progress@e2e.local'],
            ['name' => 'E2E Legacy In Progress', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $legacyHistoryLearner = User::updateOrCreate(
            ['email' => 'legacy-history@e2e.local'],
            ['name' => 'E2E Legacy History', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true],
        );
        $emptyTenant = Tenant::updateOrCreate(
            ['slug' => 'course-empty-e2e'],
            ['name' => 'E2E Course Empty State'],
        );
        $emptyAdmin = User::updateOrCreate(
            ['email' => 'course-empty-admin@e2e.local'],
            ['name' => 'E2E Course Empty Admin', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'tenant_id' => $emptyTenant->id, 'is_active' => true],
        );
        $emptyPackage = Package::updateOrCreate(
            ['slug' => 'course-empty-e2e'],
            ['name' => 'E2E Course Empty Package', 'price_monthly' => 0, 'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false],
        );
        Subscription::updateOrCreate(
            ['tenant_id' => $emptyTenant->id],
            ['package_id' => $emptyPackage->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => null],
        );

        $course = Course::where('code', 'course-e2e-runtime')->first();
        if ($course === null) {
            $course = DB::transaction(function () use ($admin): Course {
                $course = Course::forceCreate(['code' => 'course-e2e-runtime', 'next_version_number' => 2, 'created_by' => $admin->id]);
                $version = CourseVersion::forceCreate([
                    'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
                    'title' => 'Course Keamanan E2E', 'description' => 'Perjalanan belajar aman untuk validasi browser.',
                    'learning_objectives' => ['Mengenali risiko', 'Menerapkan respons aman'],
                    'estimated_duration_minutes' => 15, 'created_by' => $admin->id,
                ]);
                $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Fondasi Keamanan', 'description' => 'Materi inti.', 'position' => 1]);

                $article = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Kenali Risiko', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60]);
                $articleContent = ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<h2>Kenali risiko digital</h2><p>Periksa pengirim, tautan, dan konteks sebelum bertindak.</p>']);

                $videoBytes = 'course-e2e-private-video';
                $videoKey = 'course-media/'.$version->id.'/course-e2e.mp4';
                $posterKey = 'course-media/'.$version->id.'/course-e2e.png';
                $captionKey = 'course-media/'.$version->id.'/course-e2e.vtt';
                $articleImageKey = 'course-media/'.$version->id.'/course-e2e-article.png';
                Storage::disk('private')->put($videoKey, $videoBytes);
                Storage::disk('private')->put($posterKey, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
                Storage::disk('private')->put($captionKey, "WEBVTT\n\n00:00.000 --> 00:02.000\nPraktik keamanan yang baik.\n");
                Storage::disk('private')->put($articleImageKey, base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAJCAYAAAA7KqwyAAAAAXNSR0IArs4c6QAAAARnQU1BAACxjwv8YQUAAAAJcEhZcwAADsMAAA7DAcdvqGQAAAAZSURBVChTY7j96t9/SjADugCpeNSAYWEAAEmPHT/hyufBAAAAAElFTkSuQmCC'));
                $asset = fn (string $kind, string $key, string $mime, string $name): MediaAsset => MediaAsset::forceCreate([
                    'course_version_id' => $version->id, 'kind' => $kind, 'storage_disk' => 'private', 'storage_key' => $key,
                    'mime_type' => $mime, 'byte_size' => Storage::disk('private')->size($key),
                    'sha256' => hash('sha256', Storage::disk('private')->get($key)), 'original_filename' => $name, 'created_by' => $admin->id,
                ]);
                $videoAsset = $asset('video', $videoKey, 'video/mp4', 'course-e2e.mp4');
                $posterAsset = $asset('poster', $posterKey, 'image/png', 'course-e2e.png');
                $captionAsset = $asset('caption', $captionKey, 'text/vtt', 'course-e2e.vtt');
                $articleImage = $asset('image', $articleImageKey, 'image/png', 'course-e2e-article.png');
                $articleContent->update(['content_html' => '<h2>Kenali risiko digital</h2><p>Periksa pengirim, tautan, dan konteks sebelum bertindak.</p><div class="callout callout-tip">Verifikasi melalui kanal resmi.</div><figure class="align-right"><img src="/course-media/'.$articleImage->id.'" alt="Diagram verifikasi pengirim" class="media-size-medium"><figcaption>Alur verifikasi aman</figcaption></figure>']);
                $video = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'video', 'title' => 'Respons Aman', 'position' => 2, 'is_required' => true, 'estimated_duration_seconds' => 10]);
                VideoContent::forceCreate(['learning_item_id' => $video->id, 'source_type' => 'private', 'media_asset_id' => $videoAsset->id, 'poster_media_asset_id' => $posterAsset->id, 'duration_seconds' => 10]);
                VideoCaptionTrack::forceCreate(['video_learning_item_id' => $video->id, 'language_code' => 'id', 'label' => 'Bahasa Indonesia', 'source_type' => 'uploaded', 'media_asset_id' => $captionAsset->id, 'is_default' => true]);

                $quizItem = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Evaluasi Akhir', 'position' => 3, 'is_required' => true, 'estimated_duration_seconds' => 120]);
                $quiz = Quiz::forceCreate(['training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null, 'title' => 'Evaluasi Akhir', 'passing_score' => 100, 'duration_minutes' => 5, 'is_active' => true]);
                $quiz->questions()->create(['position' => 1, 'question' => 'Apa langkah pertama saat menerima tautan mencurigakan?', 'options' => ['Klik segera', 'Verifikasi pengirim dan laporkan'], 'correct_index' => 1, 'explanation' => 'Verifikasi mencegah interaksi dengan tautan berbahaya.']);
                QuizPlacement::forceCreate(['learning_item_id' => $quizItem->id, 'quiz_id' => $quiz->id, 'purpose' => 'module_quiz', 'base_attempt_limit' => 1, 'learner_instructions' => 'Selesaikan evaluasi untuk menutup Course.']);

                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
                DB::statement('SET CONSTRAINTS ALL DEFERRED');
                $version->forceFill(['state' => 'published', 'published_by' => $admin->id, 'published_at' => now()])->save();
                $course->forceFill(['current_published_version_id' => $version->id])->save();

                return $course;
            });
        }

        $package = Package::where('slug', 'pro')->sole();
        $package->courses()->syncWithoutDetaching([$course->id => ['created_by' => $admin->id, 'created_at' => now()]]);
        $existingAssignment = $course->assignments()->where('learner_id', $existingLearner->id)->first();
        if ($existingAssignment === null) {
            $existingAssignment = app(CourseAssignmentService::class)->create($admin, $existingLearner->id, $course->id);
        }
        $version = $course->currentPublishedVersion()->sole();
        $items = LearningItem::query()->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')->where('course_modules.course_version_id', $version->id)->pluck('learning_items.id', 'learning_items.type');
        $previewVersion = app(CourseDraftService::class)->getOrCreateDraft($platform, $course->fresh());
        $previewItems = LearningItem::query()->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')->where('course_modules.course_version_id', $previewVersion->id)->pluck('learning_items.id', 'learning_items.type');
        QuizPlacement::query()->where('learning_item_id', $previewItems['quiz'])->update(['base_attempt_limit' => 2]);

        $caseBuilderCourse = Course::where('code', 'course-e2e-case-builder')->first();
        if ($caseBuilderCourse === null) {
            $caseBuilderCourse = DB::transaction(function () use ($platform): Course {
                $course = Course::forceCreate(['code' => 'course-e2e-case-builder', 'next_version_number' => 2, 'created_by' => $platform->id]);
                $version = CourseVersion::forceCreate([
                    'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Case Study Builder E2E',
                    'description' => 'Draf khusus validasi authoring dan Preview Case Study.', 'learning_objectives' => ['Memilih respons aman'],
                    'estimated_duration_minutes' => 10, 'created_by' => $platform->id,
                ]);
                $course->forceFill(['current_draft_version_id' => $version->id])->save();
                $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Keputusan Insiden', 'position' => 1]);
                $item = LearningItem::forceCreate([
                    'course_module_id' => $module->id, 'type' => 'case_study', 'title' => 'Respons Phishing E2E',
                    'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 300,
                ]);
                CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id, 'instructions' => 'Pilih respons paling aman untuk setiap situasi.']);

                return $course;
            });
        }
        $caseBuilderVersion = $caseBuilderCourse->currentDraftVersion()->sole();
        $caseBuilderModule = $caseBuilderVersion->modules()->sole();
        $caseBuilderItem = $caseBuilderModule->learningItems()->where('type', 'case_study')->sole();

        $validLegacy = CaseStudy::updateOrCreate(
            ['title' => 'Legacy Phishing E2E Valid'],
            ['description' => 'Konten legacy valid untuk browser import.', 'difficulty' => 'intermediate', 'duration_minutes' => 8, 'is_active' => true, 'status' => 'published'],
        );
        CaseScene::updateOrCreate(
            ['case_study_id' => $validLegacy->id, 'order' => 1],
            ['situation' => 'Pesan meminta kredensial secara mendesak.', 'options' => [
                ['text' => 'Laporkan melalui kanal resmi.', 'quality' => 'best', 'feedback' => 'Verifikasi melalui kanal resmi membatasi risiko.'],
                ['text' => 'Kirim kredensial.', 'quality' => 'poor', 'feedback' => 'Kredensial tidak boleh dibagikan.'],
            ]],
        );
        $legacyScene = CaseScene::query()
            ->where('case_study_id', $validLegacy->id)
            ->where('order', 1)
            ->sole();
        $legacyInProgress = CaseParticipation::updateOrCreate(
            ['user_id' => $legacyInProgressLearner->id, 'case_study_id' => $validLegacy->id],
            ['tenant_id' => $tenant->id, 'status' => 'in_progress', 'score' => null, 'decisions' => null, 'completed_at' => null],
        );
        $legacyHistory = CaseParticipation::updateOrCreate(
            ['user_id' => $legacyHistoryLearner->id, 'case_study_id' => $validLegacy->id],
            ['tenant_id' => $tenant->id, 'status' => 'completed', 'score' => 100, 'decisions' => [$legacyScene->id => 0], 'completed_at' => now()],
        );
        UserFeatureAccess::updateOrCreate(
            ['user_id' => $legacyHistoryLearner->id, 'feature_key' => 'case_studies'],
            ['tenant_id' => $tenant->id, 'is_allowed' => false, 'granted_by' => $admin->id, 'granted_at' => now()],
        );
        $invalidLegacy = CaseStudy::updateOrCreate(
            ['title' => 'Legacy Phishing E2E Invalid'],
            ['description' => 'Konten legacy invalid untuk penolakan browser.', 'difficulty' => 'intermediate', 'duration_minutes' => 8, 'is_active' => true, 'status' => 'published'],
        );
        CaseScene::updateOrCreate(
            ['case_study_id' => $invalidLegacy->id, 'order' => 1],
            ['situation' => 'Definisi ini sengaja tidak valid.', 'options' => [
                ['text' => 'Hanya satu opsi.', 'quality' => 'best', 'feedback' => 'Tidak cukup opsi.'],
            ]],
        );

        $caseRuntimeCourse = Course::where('code', 'course-e2e-case-runtime')->first();
        if ($caseRuntimeCourse === null) {
            $caseRuntimeCourse = DB::transaction(function () use ($platform): Course {
                $course = Course::forceCreate(['code' => 'course-e2e-case-runtime', 'next_version_number' => 2, 'created_by' => $platform->id]);
                $version = CourseVersion::forceCreate([
                    'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Case Study Learner E2E',
                    'description' => 'Course khusus validasi keputusan learner.', 'learning_objectives' => ['Merespons insiden'],
                    'estimated_duration_minutes' => 10, 'created_by' => $platform->id,
                ]);
                $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Simulasi Keputusan', 'position' => 1]);
                $item = LearningItem::forceCreate([
                    'course_module_id' => $module->id, 'type' => 'case_study', 'title' => 'Respons Kebocoran E2E',
                    'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 300,
                ]);
                CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id, 'instructions' => 'Pilih satu respons pada setiap adegan.']);
                $scene = CourseCaseStudyScene::forceCreate(['learning_item_id' => $item->id, 'position' => 1, 'situation' => 'Token API terlihat di repositori publik.']);
                CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 1, 'option_text' => 'Rotasi token dan laporkan insiden.', 'quality' => 'best', 'feedback' => 'Respons cepat membatasi dampak kebocoran.']);
                CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 2, 'option_text' => 'Biarkan token tetap aktif.', 'quality' => 'poor', 'feedback' => 'Token yang terekspos harus segera dicabut.']);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
                DB::statement('SET CONSTRAINTS ALL DEFERRED');
                $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
                $course->forceFill(['current_published_version_id' => $version->id])->save();

                return $course;
            });
        }
        $package->courses()->syncWithoutDetaching([$caseRuntimeCourse->id => ['created_by' => $platform->id, 'created_at' => now()]]);
        $caseAssignment = $caseRuntimeCourse->assignments()->where('learner_id', $caseLearner->id)->first();
        if ($caseAssignment === null) {
            $caseAssignment = app(CourseAssignmentService::class)->create($admin, $caseLearner->id, $caseRuntimeCourse->id);
        }
        $caseUnknownAssignment = $caseRuntimeCourse->assignments()->where('learner_id', $caseUnknownLearner->id)->first();
        if ($caseUnknownAssignment === null) {
            $caseUnknownAssignment = app(CourseAssignmentService::class)->create($admin, $caseUnknownLearner->id, $caseRuntimeCourse->id);
        }
        $caseRuntimeVersion = $caseRuntimeCourse->currentPublishedVersion()->sole();
        $caseRuntimeItem = LearningItem::query()->whereIn('course_module_id', $caseRuntimeVersion->modules()->select('id'))->where('type', 'case_study')->sole();
        $caseRuntimeScene = $caseRuntimeItem->caseStudyContent->scenes()->with('options')->sole();

        $caseSequentialCourse = Course::where('code', 'course-e2e-case-sequential')->first();
        if ($caseSequentialCourse === null) {
            $caseSequentialCourse = DB::transaction(function () use ($platform): Course {
                $course = Course::forceCreate(['code' => 'course-e2e-case-sequential', 'next_version_number' => 2, 'created_by' => $platform->id]);
                $version = CourseVersion::forceCreate([
                    'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Case Study Sequential E2E',
                    'description' => 'Course khusus validasi unlock server-authoritative.', 'learning_objectives' => ['Melanjutkan materi secara berurutan'],
                    'estimated_duration_minutes' => 10, 'created_by' => $platform->id,
                ]);
                $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Urutan Keputusan', 'position' => 1]);
                $case = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'case_study', 'title' => 'Gerbang Keputusan E2E', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 180]);
                CourseCaseStudyContent::forceCreate(['learning_item_id' => $case->id, 'instructions' => 'Selesaikan keputusan untuk membuka materi berikutnya.']);
                $scene = CourseCaseStudyScene::forceCreate(['learning_item_id' => $case->id, 'position' => 1, 'situation' => 'Akun layanan menunjukkan aktivitas anomali.']);
                CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 1, 'option_text' => 'Blokir sesi dan investigasi.', 'quality' => 'best', 'feedback' => 'Pembatasan cepat mengurangi dampak.']);
                CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 2, 'option_text' => 'Abaikan aktivitas tersebut.', 'quality' => 'poor', 'feedback' => 'Aktivitas anomali harus ditangani.']);
                $article = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Panduan Lanjutan E2E', 'position' => 2, 'is_required' => true, 'estimated_duration_seconds' => 60]);
                ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<p>Materi ini hanya terbuka setelah keputusan tersimpan.</p>']);
                $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
                $course->forceFill(['current_published_version_id' => $version->id])->save();

                return $course;
            });
        }
        $package->courses()->syncWithoutDetaching([$caseSequentialCourse->id => ['created_by' => $platform->id, 'created_at' => now()]]);
        $caseSequentialAssignment = $caseSequentialCourse->assignments()->where('learner_id', $caseSequentialLearner->id)->first();
        if ($caseSequentialAssignment === null) {
            $caseSequentialAssignment = app(CourseAssignmentService::class)->create($admin, $caseSequentialLearner->id, $caseSequentialCourse->id);
        }
        $caseSequentialItems = LearningItem::query()->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $caseSequentialCourse->current_published_version_id)->pluck('learning_items.id', 'learning_items.type');

        $metadata = [
            'adminEmail' => $admin->email,
            'emptyAdminEmail' => $emptyAdmin->email,
            'learnerEmail' => $learner->email,
            'password' => 'password',
            'courseId' => $course->id,
            'existingAssignmentId' => $existingAssignment->id,
            'articleItemId' => $items['article'],
            'videoItemId' => $items['video'],
            'quizItemId' => $items['quiz'],
            'previewVersionId' => $previewVersion->id,
            'previewArticleItemId' => $previewItems['article'],
            'previewVideoItemId' => $previewItems['video'],
            'previewQuizItemId' => $previewItems['quiz'],
            'caseLearnerEmail' => $caseLearner->email,
            'caseUnknownLearnerEmail' => $caseUnknownLearner->email,
            'caseSequentialLearnerEmail' => $caseSequentialLearner->email,
            'caseBuilderCourseId' => $caseBuilderCourse->id,
            'caseBuilderVersionId' => $caseBuilderVersion->id,
            'caseBuilderModuleId' => $caseBuilderModule->id,
            'caseBuilderItemId' => $caseBuilderItem->id,
            'caseAssignmentId' => $caseAssignment->id,
            'caseUnknownAssignmentId' => $caseUnknownAssignment->id,
            'caseSequentialAssignmentId' => $caseSequentialAssignment->id,
            'caseSequentialItemId' => $caseSequentialItems['case_study'],
            'caseSequentialArticleItemId' => $caseSequentialItems['article'],
            'caseRuntimeItemId' => $caseRuntimeItem->id,
            'caseRuntimeSceneId' => $caseRuntimeScene->id,
            'caseRuntimePoorOptionId' => $caseRuntimeScene->options->firstWhere('quality', 'poor')->id,
            'validLegacyCaseStudyId' => $validLegacy->id,
            'invalidLegacyCaseStudyId' => $invalidLegacy->id,
            'legacyInProgressLearnerEmail' => $legacyInProgressLearner->email,
            'legacyHistoryLearnerEmail' => $legacyHistoryLearner->email,
            'legacyInProgressParticipationId' => $legacyInProgress->id,
            'legacyHistoryParticipationId' => $legacyHistory->id,
            'legacySceneId' => $legacyScene->id,
            'previewBaselineCounts' => $this->learnerRuntimeCounts(),
        ];
        $directory = base_path('tests/e2e/.fixtures');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        file_put_contents($directory.'/course.json', json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->info('Course E2E fixture ready and repeatable.');

        return static::SUCCESS;
    }

    private function capturePreviewCounts(): int
    {
        $path = base_path('tests/e2e/.fixtures/course.json');
        if (! is_file($path)) {
            $this->error('Preview verification metadata is missing.');

            return static::FAILURE;
        }

        $metadata = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        $metadata['previewBaselineCounts'] = $this->learnerRuntimeCounts();
        file_put_contents($path, json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->info('Preview learner runtime baseline captured.');

        return static::SUCCESS;
    }

    private function verifyPreviewCounts(): int
    {
        $path = base_path('tests/e2e/.fixtures/course.json');
        if (! is_file($path)) {
            $this->error('Preview verification metadata is missing.');

            return static::FAILURE;
        }
        $metadata = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (($metadata['previewBaselineCounts'] ?? null) !== $this->learnerRuntimeCounts()) {
            $this->error('Preview changed learner runtime persistence or learner lifecycle audit counts.');

            return static::FAILURE;
        }
        $this->info('Preview learner runtime persistence and learner lifecycle audit counts remain unchanged.');

        return static::SUCCESS;
    }

    /** @return array<string, int> */
    private function learnerRuntimeCounts(): array
    {
        return [
            'assignments' => DB::table('course_assignments')->count(),
            'completions' => DB::table('course_item_completions')->count(),
            'video_progress' => DB::table('course_video_progress')->count(),
            'video_sessions' => DB::table('course_video_playback_sessions')->count(),
            'quiz_attempts' => DB::table('quiz_attempts')->whereNotNull('course_assignment_id')->count(),
            'case_submissions' => DB::table('course_case_study_submissions')->count(),
            'case_decisions' => DB::table('course_case_study_decisions')->count(),
            'attempt_grants' => DB::table('course_quiz_attempt_grants')->count(),
            'certificates' => DB::table('course_certificates')->count(),
            'learner_audits' => DB::table('audit_logs')->whereIn('action', [
                'course.assignment_created',
                'course.quiz_started',
                'course.quiz_submitted',
                'course.quiz_needs_attention',
                'course.completed',
                'course.certificate_issued',
                'course.quiz_extra_attempt_granted',
                'course.case_study_submitted',
            ])->count(),
        ];
    }
}

<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\CaseScene;
use App\Models\CaseStudy;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseTargetedRemediation;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\OrganizationalUnit;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Services\AwarenessProgramService;
use App\Services\AwarenessTaxonomyService;
use App\Services\CourseAssignmentLifecycleService;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\CourseDraftService;
use App\Services\CourseGovernanceService;
use App\Services\CoursePublicationService;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseQuizRuntimeService;
use App\Services\CourseTargetedRemediationService;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$identity = CourseTestDatabaseIdentity::assert(requireApplicationRole: true);
DB::setDefaultConnection('pgsql_owner');

$fixturePath = $root.'/tests/e2e/.fixtures/course.json';
$mode = $argv[1] ?? '--seed';

$runtimeCounts = static fn (): array => [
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

if (preg_match('/^--age-video-session=([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', $mode, $matches) === 1) {
    $updated = DB::table('course_video_playback_sessions')
        ->where('id', $matches[1])
        ->update(['last_server_received_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '10 seconds'")]);
    if ($updated !== 1) {
        throw new RuntimeException('Course QA video playback session was not found.');
    }
    fwrite(STDOUT, "Course QA video playback session aged.\n");
    exit(0);
}

if (in_array($mode, ['--capture-preview-baseline', '--verify-preview', '--verify-retirement-precondition', '--verify-retirement', '--expire-subscription', '--reactivate-subscription'], true)) {
    if (! is_file($fixturePath)) {
        throw new RuntimeException('Course QA fixture metadata is missing.');
    }

    $metadata = json_decode((string) file_get_contents($fixturePath), true, 16, JSON_THROW_ON_ERROR);

    if (in_array($mode, ['--expire-subscription', '--reactivate-subscription'], true)) {
        $tenantId = DB::table('users')->where('email', $metadata['adminEmail'])->value('tenant_id');
        $subscription = DB::table('subscriptions')->where('tenant_id', $tenantId)->where('status', 'active')->latest('id')->first();
        if ($tenantId === null || $subscription === null) {
            throw new RuntimeException('Course QA active subscription was not found.');
        }
        DB::table('subscriptions')->where('id', $subscription->id)->update([
            'ends_at' => $mode === '--expire-subscription' ? now()->subMinute() : null,
            'updated_at' => now(),
        ]);
        fwrite(STDOUT, $mode === '--expire-subscription' ? "Course QA subscription expired.\n" : "Course QA subscription reactivated.\n");
        exit(0);
    }

    if ($mode === '--capture-preview-baseline') {
        $metadata['previewBaselineCounts'] = $runtimeCounts();
        file_put_contents($fixturePath, json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        fwrite(STDOUT, "Preview learner runtime baseline captured.\n");
        exit(0);
    }

    if ($mode === '--verify-preview') {
        if (($metadata['previewBaselineCounts'] ?? null) !== $runtimeCounts()) {
            throw new RuntimeException('Preview changed learner runtime persistence or learner lifecycle audit counts.');
        }
        fwrite(STDOUT, "Preview learner runtime persistence and learner lifecycle audit counts remain unchanged.\n");
        exit(0);
    }

    $assignment = DB::table('course_assignments')->where('id', $metadata['retirementAssignmentId'])->first();
    if ($mode === '--verify-retirement-precondition') {
        $course = DB::table('courses')->where('id', $metadata['retirementCourseId'])->first();
        $completionCount = DB::table('course_item_completions')->where('course_assignment_id', $metadata['retirementAssignmentId'])->count();
        if ($assignment === null
            || $assignment->status !== 'assigned'
            || (int) $assignment->course_version_id !== (int) $metadata['retirementPinnedVersionId']
            || $completionCount !== 0
            || $course === null
            || $course->retired_at !== null
            || (int) $course->current_published_version_id !== (int) $metadata['retirementCurrentPublishedVersionId']) {
            throw new RuntimeException('Retirement continuation precondition is not an incomplete v1 assignment with a later v2 publication.');
        }
        fwrite(STDOUT, json_encode([
            'assignment_status' => $assignment->status,
            'completion_count' => $completionCount,
            'pinned_version' => $metadata['retirementPinnedVersionNumber'],
            'current_published_version' => $metadata['retirementCurrentPublishedVersionNumber'],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
        exit(0);
    }

    $certificates = DB::table('course_certificates')->where('course_assignment_id', $metadata['retirementAssignmentId'])->get();
    $course = DB::table('courses')->where('id', $metadata['retirementCourseId'])->first();
    if ($assignment === null
        || $assignment->status !== 'completed'
        || (int) $assignment->course_version_id !== (int) $metadata['retirementPinnedVersionId']
        || $course === null
        || $course->retired_at === null
        || (int) $course->current_published_version_id !== (int) $metadata['retirementCurrentPublishedVersionId']
        || $certificates->count() !== 1) {
        throw new RuntimeException('Retirement continuation must finish the preserved assignment with exactly one certificate.');
    }
    $certificate = $certificates->sole();
    if (! is_string($certificate->verification_code) || trim($certificate->verification_code) === '') {
        throw new RuntimeException('Retirement continuation certificate reference is missing.');
    }
    fwrite(STDOUT, json_encode([
        'assignment_status' => $assignment->status,
        'certificate_count' => 1,
        'verification_code' => $certificate->verification_code,
        'pinned_version' => $metadata['retirementPinnedVersionNumber'],
        'current_published_version' => $metadata['retirementCurrentPublishedVersionNumber'],
    ], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(0);
}

Artisan::call('migrate:fresh', ['--force' => true]);
fwrite(STDOUT, Artisan::output());
Artisan::call('db:seed', ['--force' => true]);
fwrite(STDOUT, Artisan::output());

$platform = User::where('email', 'superadmin@platform.local')->sole();
$tenant = Tenant::create(['name' => 'E2E Test Tenant', 'slug' => 'e2e', 'status' => 'active']);
$tenant->forceFill(['onboarding_completed_at' => now()])->save();
$admin = User::create([
    'name' => 'E2E Tenant Admin',
    'email' => 'admin@e2e.local',
    'password' => 'password',
    'role' => UserRole::TenantAdmin,
    'tenant_id' => $tenant->id,
    'is_active' => true,
]);
$package = Package::where('slug', 'pro')->sole();
Subscription::create([
    'tenant_id' => $tenant->id,
    'package_id' => $package->id,
    'kind' => 'standard',
    'status' => 'active',
    'started_at' => now()->subMinute(),
]);

$learner = User::create(['name' => 'E2E Course Learner', 'email' => 'course-learner@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$runtimeJourneyLearner = User::create(['name' => 'Learner Runtime G3', 'email' => 'course-runtime-g3@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$existingLearner = User::create(['name' => 'E2E Existing Learner', 'email' => 'course-existing@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$caseLearner = User::create(['name' => 'E2E Case Learner', 'email' => 'course-case-learner@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$caseUnknownLearner = User::create(['name' => 'E2E Case Unknown Outcome', 'email' => 'course-case-unknown@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$caseSequentialLearner = User::create(['name' => 'E2E Case Sequential Learner', 'email' => 'course-case-sequential@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$retirementLearner = User::create(['name' => 'Learner Retirement QA', 'email' => 'course-retirement-learner@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$recurringLearner = User::create(['name' => 'Learner Siklus C3', 'email' => 'course-recurring@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$blockedProgramLearner = User::create(['name' => 'Learner Konflik C3', 'email' => 'course-program-blocked@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$pathFreshLearner = User::create(['name' => 'Learner Path Baru E2', 'email' => 'course-path-fresh@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$pathHistoricalLearner = User::create(['name' => 'Learner Path Historis E2', 'email' => 'course-path-historical@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$pathRequireFreshLearner = User::create(['name' => 'Learner Path Fresh E2', 'email' => 'course-path-require-fresh@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$pathBlockedLearner = User::create(['name' => 'Learner Path Perlu Perhatian E2', 'email' => 'course-path-blocked@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$pathCancelledLearner = User::create(['name' => 'Learner Path Dibatalkan E2', 'email' => 'course-path-cancelled@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true]);
$programFinance = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'program-finance-e2e', 'name' => 'Finance Program E2E', 'is_active' => true]);
$programHr = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'program-hr-e2e', 'name' => 'HR Program E2E', 'is_active' => true]);
$programRecurring = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'program-recurring-c3-e2e', 'name' => 'Siklus C3 E2E', 'is_active' => true]);
$programBlocked = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'program-blocked-c3-e2e', 'name' => 'Konflik C3 E2E', 'is_active' => true]);
foreach ([$learner, $existingLearner] as $member) {
    DB::table('organizational_unit_memberships')->insert(['tenant_id' => $tenant->id, 'organizational_unit_id' => $programFinance->id, 'user_id' => $member->id, 'created_at' => now(), 'updated_at' => now()]);
}
DB::table('organizational_unit_memberships')->insert(['tenant_id' => $tenant->id, 'organizational_unit_id' => $programHr->id, 'user_id' => $caseLearner->id, 'created_at' => now(), 'updated_at' => now()]);
DB::table('organizational_unit_memberships')->insert(['tenant_id' => $tenant->id, 'organizational_unit_id' => $programRecurring->id, 'user_id' => $recurringLearner->id, 'created_at' => now(), 'updated_at' => now()]);
DB::table('organizational_unit_memberships')->insert(['tenant_id' => $tenant->id, 'organizational_unit_id' => $programBlocked->id, 'user_id' => $blockedProgramLearner->id, 'created_at' => now(), 'updated_at' => now()]);

$emptyTenant = Tenant::create(['name' => 'E2E Course Empty State', 'slug' => 'course-empty-e2e', 'status' => 'active']);
$emptyTenant->forceFill(['onboarding_completed_at' => now()])->save();
$emptyAdmin = User::create(['name' => 'E2E Course Empty Admin', 'email' => 'course-empty-admin@e2e.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'tenant_id' => $emptyTenant->id, 'is_active' => true]);
$foreignOrganizationUnit = OrganizationalUnit::create(['tenant_id' => $emptyTenant->id, 'code' => 'foreign-legal-e2e', 'name' => 'Foreign Legal E2E', 'is_active' => true]);
$emptyPackage = Package::create(['slug' => 'course-empty-e2e', 'name' => 'E2E Course Empty Package', 'price_monthly' => 0, 'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
Subscription::create(['tenant_id' => $emptyTenant->id, 'package_id' => $emptyPackage->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);

$createSecureRuntimeCourse = function (string $code, string $title) use ($admin): Course {
    return DB::transaction(function () use ($admin, $code, $title): Course {
        $course = Course::forceCreate(['code' => $code, 'next_version_number' => 2, 'created_by' => $admin->id]);
        $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => $title, 'description' => 'Perjalanan belajar aman untuk validasi browser.', 'learning_objectives' => ['Mengenali risiko', 'Menerapkan respons aman'], 'estimated_duration_minutes' => 15, 'created_by' => $admin->id]);
        $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Fondasi Keamanan', 'description' => 'Materi inti.', 'position' => 1]);
        $article = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Kenali Risiko', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60]);
        $articleContent = ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<h2>Kenali risiko digital</h2><p>Periksa pengirim, tautan, dan konteks sebelum bertindak.</p>']);

        $videoKey = 'course-media/'.$version->id.'/'.Str::uuid().'.mp4';
        $posterKey = 'course-media/'.$version->id.'/'.Str::uuid().'.png';
        $captionKey = 'course-media/'.$version->id.'/'.Str::uuid().'.vtt';
        $articleImageKey = 'course-media/'.$version->id.'/'.Str::uuid().'.png';
        Storage::disk('private')->put($videoKey, 'course-e2e-private-video');
        Storage::disk('private')->put($posterKey, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        Storage::disk('private')->put($captionKey, "WEBVTT\n\n00:00.000 --> 00:02.000\nPraktik keamanan yang baik.\n");
        Storage::disk('private')->put($articleImageKey, base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAJCAYAAAA7KqwyAAAAAXNSR0IArs4c6QAAAARnQU1BAACxjwv8YQUAAAAJcEhZcwAADsMAAA7DAcdvqGQAAAAZSURBVChTY7j96t9/SjADugCpeNSAYWEAAEmPHT/hyufBAAAAAElFTkSuQmCC'));
        $asset = fn (string $kind, string $key, string $mime, string $name): MediaAsset => MediaAsset::forceCreate(['course_version_id' => $version->id, 'kind' => $kind, 'storage_disk' => 'private', 'storage_key' => $key, 'mime_type' => $mime, 'byte_size' => Storage::disk('private')->size($key), 'sha256' => hash('sha256', Storage::disk('private')->get($key)), 'original_filename' => $name, 'created_by' => $admin->id]);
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
};
$course = $createSecureRuntimeCourse('course-e2e-runtime', 'Course Keamanan E2E');
$runtimeJourneyCourse = $createSecureRuntimeCourse('course-e2e-runtime-g3', 'Course Runtime G3');
$package->courses()->attach($course->id, ['created_by' => $admin->id, 'created_at' => now()]);
$package->courses()->attach($runtimeJourneyCourse->id, ['created_by' => $admin->id, 'created_at' => now()]);
$recurringCourse = DB::transaction(function () use ($admin): Course {
    $course = Course::forceCreate(['code' => 'course-e2e-recurring-c3', 'next_version_number' => 2, 'created_by' => $admin->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Recurring Awareness E2E', 'description' => 'Course ringkas untuk validasi siklus pelatihan berulang.',
        'learning_objectives' => ['Mengenali siklus pelatihan berulang'], 'estimated_duration_minutes' => 3,
        'created_by' => $admin->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Siklus Awareness', 'position' => 1]);
    $article = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Praktik Siklus Aman',
        'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<h2>Praktik siklus aman</h2><p>Selesaikan materi ini untuk membuktikan evidence setiap siklus tetap independen.</p>']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $admin->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    return $course;
});
$package->courses()->attach($recurringCourse->id, ['created_by' => $admin->id, 'created_at' => now()]);
$recurringVersion = $recurringCourse->currentPublishedVersion()->sole();
$recurringItem = $recurringVersion->modules()->sole()->learningItems()->sole();
$remediationTargetCourse = DB::transaction(function () use ($admin): Course {
    $course = Course::forceCreate(['code' => 'course-e2e-remediation-target-g3', 'next_version_number' => 2, 'created_by' => $admin->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Penguatan Remediasi G3', 'description' => 'Course artikel khusus validasi remediasi terarah.',
        'learning_objectives' => ['Menerapkan penguatan terarah'], 'estimated_duration_minutes' => 3,
        'created_by' => $admin->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Penguatan Terarah', 'position' => 1]);
    $article = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Praktik Penguatan Aman',
        'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<h2>Praktik penguatan aman</h2><p>Terapkan langkah penguatan yang diberikan administrator.</p>']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $admin->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    return $course;
});
$package->courses()->attach($remediationTargetCourse->id, ['created_by' => $admin->id, 'created_at' => now()]);
$pathCatalogue = app(LearningPathService::class)->create($platform, [
    'code' => 'path-assignment-e2e',
    'name' => 'Path Snapshot E2',
    'description' => 'Snapshot awal untuk validasi pengalaman learner.',
]);
app(LearningPathService::class)->syncCourses($platform, $pathCatalogue, [
    ['course_id' => $recurringCourse->id, 'is_required' => true],
    ['course_id' => $course->id, 'is_required' => false],
]);
$pathCatalogue = app(LearningPathService::class)->activate($platform, $pathCatalogue);
$overlapPath = app(LearningPathService::class)->create($platform, [
    'code' => 'path-program-overlap-g3',
    'name' => 'Path Overlap Program G3',
    'description' => 'Path khusus pembuktian reuse canonical assignment Program dan Path.',
]);
app(LearningPathService::class)->syncCourses($platform, $overlapPath, [
    ['course_id' => $course->id, 'is_required' => true],
]);
$overlapPath = app(LearningPathService::class)->activate($platform, $overlapPath);

$completedPathCourse = static function (User $pathLearner) use ($tenant, $admin, $recurringCourse, $recurringVersion): CourseAssignment {
    return CourseAssignment::forceCreate([
        'tenant_id' => $tenant->id,
        'learner_id' => $pathLearner->id,
        'course_id' => $recurringCourse->id,
        'course_version_id' => $recurringVersion->id,
        'assigned_by' => $admin->id,
        'status' => CourseAssignmentStatus::Completed,
        'assigned_at' => now()->subDays(3),
        'started_at' => now()->subDays(3),
        'completed_at' => now()->subDays(2),
    ]);
};
$completedPathCourse($pathHistoricalLearner);
$historicalPathAssignment = app(LearningPathAssignmentService::class)->assign(
    $admin,
    $pathHistoricalLearner->id,
    $pathCatalogue->id,
    AwarenessProgramCompletionPolicy::AcceptExistingCompletion,
);
$completedPathCourse($pathRequireFreshLearner);
$requireFreshPathAssignment = app(LearningPathAssignmentService::class)->assign(
    $admin,
    $pathRequireFreshLearner->id,
    $pathCatalogue->id,
    AwarenessProgramCompletionPolicy::RequireFreshCompletion,
);
$blockedPathAssignment = app(LearningPathAssignmentService::class)->assign(
    $admin,
    $pathBlockedLearner->id,
    $pathCatalogue->id,
    AwarenessProgramCompletionPolicy::AcceptExistingCompletion,
);
$cancelledPathAssignment = app(LearningPathAssignmentService::class)->assign(
    $admin,
    $pathCancelledLearner->id,
    $pathCatalogue->id,
    AwarenessProgramCompletionPolicy::RequireFreshCompletion,
);
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
    (string) $tenant->id,
    (string) $admin->id,
]);
$cancelledPathAssignment = app(LearningPathAssignmentService::class)->cancel(
    $admin,
    $cancelledPathAssignment,
    'Pembatalan deterministik untuk pelaporan F3.',
);
$blockedRequiredCourseAssignment = $blockedPathAssignment->courseSnapshots()->where('is_required', true)->sole()->courseAssignment;
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
    (string) $tenant->id,
    (string) $pathBlockedLearner->id,
]);
app(CourseAssignmentLifecycleService::class)->start($blockedRequiredCourseAssignment);
$blockedRequiredCourseAssignment->refresh();
$blockedRequiredCourseAssignment->forceFill(['status' => CourseAssignmentStatus::NeedsAttention])->save();
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
    (string) $tenant->id,
    (string) $admin->id,
]);

app(LearningPathService::class)->updateMetadata($platform, $pathCatalogue, [
    'name' => 'Path Aktif E2',
    'description' => 'Definisi katalog terkini setelah snapshot historis dibuat.',
]);
$pathCatalogue = $pathCatalogue->fresh();
$existingAssignment = app(CourseAssignmentService::class)->create($admin, $existingLearner->id, $course->id);
$version = $course->currentPublishedVersion()->sole();
$items = LearningItem::query()->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')->where('course_modules.course_version_id', $version->id)->pluck('learning_items.id', 'learning_items.type');
$runtimeJourneyVersion = $runtimeJourneyCourse->currentPublishedVersion()->sole();
$runtimeJourneyItems = LearningItem::query()->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')->where('course_modules.course_version_id', $runtimeJourneyVersion->id)->pluck('learning_items.id', 'learning_items.type');
$previewVersion = app(CourseDraftService::class)->getOrCreateDraft($platform, $course->fresh());
app(CourseGovernanceService::class)->update($platform, $course->fresh(), $previewVersion->id, [
    'content_owner_id' => $platform->id,
    'last_reviewed_on' => today()->subDay()->toDateString(),
    'review_due_on' => today()->addYear()->toDateString(),
    'references' => [['label' => 'Course builder fixture policy']],
]);
$previewItems = LearningItem::query()->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')->where('course_modules.course_version_id', $previewVersion->id)->pluck('learning_items.id', 'learning_items.type');
QuizPlacement::query()->where('learning_item_id', $previewItems['quiz'])->update(['base_attempt_limit' => 2]);

$awarenessCourse = DB::transaction(function () use ($platform): Course {
    $course = Course::forceCreate(['code' => 'course-e2e-awareness-taxonomy', 'next_version_number' => 2, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Course Awareness Taxonomy E2E',
        'description' => 'Draft khusus validasi Audience dan Awareness Topics.',
        'learning_objectives' => ['Mengidentifikasi risiko phishing'],
        'estimated_duration_minutes' => 8,
        'created_by' => $platform->id,
    ]);
    $course->forceFill(['current_draft_version_id' => $version->id])->save();
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Phishing Awareness', 'position' => 1]);
    $item = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Kenali Phishing', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 90]);
    ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Periksa identitas pengirim sebelum bertindak.</p>']);

    return $course;
});
app(CourseGovernanceService::class)->update($platform, $awarenessCourse, $awarenessCourse->current_draft_version_id, [
    'content_owner_id' => $platform->id,
    'last_reviewed_on' => today()->subDay()->toDateString(),
    'review_due_on' => today()->addYear()->toDateString(),
    'references' => [['label' => 'Awareness taxonomy fixture policy']],
]);

$caseBuilderCourse = DB::transaction(function () use ($platform): Course {
    $course = Course::forceCreate(['code' => 'course-e2e-case-builder', 'next_version_number' => 2, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Case Study Builder E2E', 'description' => 'Draf khusus validasi authoring dan Preview Case Study.', 'learning_objectives' => ['Memilih respons aman'], 'estimated_duration_minutes' => 10, 'created_by' => $platform->id]);
    $course->forceFill(['current_draft_version_id' => $version->id])->save();
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Keputusan Insiden', 'position' => 1]);
    $item = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'case_study', 'title' => 'Respons Phishing E2E', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 300]);
    CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id, 'instructions' => 'Pilih respons paling aman untuk setiap situasi.']);

    return $course;
});
$caseBuilderVersion = $caseBuilderCourse->currentDraftVersion()->sole();
app(CourseGovernanceService::class)->update($platform, $caseBuilderCourse, $caseBuilderVersion->id, [
    'content_owner_id' => $platform->id,
    'last_reviewed_on' => today()->subDay()->toDateString(),
    'review_due_on' => today()->addYear()->toDateString(),
    'references' => [['label' => 'Case Study fixture policy']],
]);
$caseBuilderModule = $caseBuilderVersion->modules()->sole();
$caseBuilderItem = $caseBuilderModule->learningItems()->where('type', 'case_study')->sole();

$validLegacy = CaseStudy::create(['title' => 'Legacy Phishing E2E Valid', 'description' => 'Konten legacy valid untuk browser import.', 'difficulty' => 'intermediate', 'duration_minutes' => 8, 'is_active' => true, 'status' => 'published']);
CaseScene::create(['case_study_id' => $validLegacy->id, 'order' => 1, 'situation' => 'Pesan meminta kredensial secara mendesak.', 'options' => [['text' => 'Laporkan melalui kanal resmi.', 'quality' => 'best', 'feedback' => 'Verifikasi melalui kanal resmi membatasi risiko.'], ['text' => 'Kirim kredensial.', 'quality' => 'poor', 'feedback' => 'Kredensial tidak boleh dibagikan.']]]);
$invalidLegacy = CaseStudy::create(['title' => 'Legacy Phishing E2E Invalid', 'description' => 'Konten legacy invalid untuk penolakan browser.', 'difficulty' => 'intermediate', 'duration_minutes' => 8, 'is_active' => true, 'status' => 'published']);
CaseScene::create(['case_study_id' => $invalidLegacy->id, 'order' => 1, 'situation' => 'Definisi ini sengaja tidak valid.', 'options' => [['text' => 'Hanya satu opsi.', 'quality' => 'best', 'feedback' => 'Tidak cukup opsi.']]]);

$makeCaseCourse = static function (string $code, string $title, User $platform, bool $sequential = false): array {
    return DB::transaction(function () use ($code, $title, $platform, $sequential): array {
        $course = Course::forceCreate(['code' => $code, 'next_version_number' => 2, 'created_by' => $platform->id]);
        $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => $title, 'description' => 'Course khusus validasi keputusan learner.', 'learning_objectives' => ['Merespons insiden'], 'estimated_duration_minutes' => 10, 'created_by' => $platform->id]);
        $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Simulasi Keputusan', 'position' => 1]);
        $item = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'case_study', 'title' => $sequential ? 'Gerbang Keputusan E2E' : 'Respons Kebocoran E2E', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 300]);
        CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id, 'instructions' => 'Pilih satu respons pada setiap adegan.']);
        $scene = CourseCaseStudyScene::forceCreate(['learning_item_id' => $item->id, 'position' => 1, 'situation' => $sequential ? 'Akun layanan menunjukkan aktivitas anomali.' : 'Token API terlihat di repositori publik.']);
        CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 1, 'option_text' => $sequential ? 'Blokir sesi dan investigasi.' : 'Rotasi token dan laporkan insiden.', 'quality' => 'best', 'feedback' => 'Respons cepat membatasi dampak kebocoran.']);
        CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 2, 'option_text' => $sequential ? 'Abaikan aktivitas tersebut.' : 'Biarkan token tetap aktif.', 'quality' => 'poor', 'feedback' => 'Token yang terekspos harus segera dicabut.']);
        $article = null;
        if ($sequential) {
            $article = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Panduan Lanjutan E2E', 'position' => 2, 'is_required' => true, 'estimated_duration_seconds' => 60]);
            ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<p>Materi ini hanya terbuka setelah keputusan tersimpan.</p>']);
        }
        $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
        $course->forceFill(['current_published_version_id' => $version->id])->save();

        return compact('course', 'item', 'scene', 'article');
    });
};
$caseRuntime = $makeCaseCourse('course-e2e-case-runtime', 'Case Study Learner E2E', $platform);
$caseSequential = $makeCaseCourse('course-e2e-case-sequential', 'Case Study Sequential E2E', $platform, true);
$package->courses()->attach([$caseRuntime['course']->id => ['created_by' => $platform->id, 'created_at' => now()], $caseSequential['course']->id => ['created_by' => $platform->id, 'created_at' => now()]]);
$caseAssignment = app(CourseAssignmentService::class)->create($admin, $caseLearner->id, $caseRuntime['course']->id);
$caseUnknownAssignment = app(CourseAssignmentService::class)->create($admin, $caseUnknownLearner->id, $caseRuntime['course']->id);
$caseSequentialAssignment = app(CourseAssignmentService::class)->create($admin, $caseSequentialLearner->id, $caseSequential['course']->id);
$caseRuntimePoorOption = $caseRuntime['scene']->options()->where('quality', 'poor')->sole();

$retirementCourse = DB::transaction(function () use ($platform): Course {
    $course = Course::forceCreate(['code' => 'course-retirement-continuation-qa', 'next_version_number' => 2, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Course Retirement Continuation QA', 'description' => 'Fixture kecil untuk bukti continuation setelah retirement.', 'learning_objectives' => ['Melanjutkan assignment historis'], 'estimated_duration_minutes' => 2, 'created_by' => $platform->id]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Materi Terakhir', 'position' => 1]);
    $article = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Langkah Terakhir', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 30]);
    ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<p>Selesaikan materi ini setelah Course retired.</p>']);
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    return $course;
});
$package->courses()->attach($retirementCourse->id, ['created_by' => $platform->id, 'created_at' => now()]);
$retirementAssignment = app(CourseAssignmentService::class)->create($admin, $retirementLearner->id, $retirementCourse->id);
$retirementPinnedVersion = $retirementCourse->currentPublishedVersion()->sole();
$retirementItem = $retirementPinnedVersion->modules()->sole()->learningItems()->sole();
$retirementReplacement = app(CourseDraftService::class)->getOrCreateDraft($platform, $retirementCourse->fresh());
$retirementReplacement->forceFill(['title' => 'Course Retirement Continuation QA v2'])->save();
$retirementTopic = app(AwarenessTaxonomyService::class)->createTopic($platform, ['code' => 'retirement-continuation-e2e', 'name' => 'Retirement Continuation']);
$retirementAudience = app(AwarenessTaxonomyService::class)->createAudience($platform, ['code' => 'retirement-learners-e2e', 'name' => 'Retirement Learners']);
app(AwarenessTaxonomyService::class)->syncVersion(
    $platform,
    $retirementCourse->fresh(),
    $retirementReplacement->id,
    [$retirementTopic->id],
    [$retirementAudience->id],
);
app(CourseGovernanceService::class)->update($platform, $retirementCourse->fresh(), $retirementReplacement->id, [
    'content_owner_id' => $platform->id,
    'last_reviewed_on' => today()->subDay()->toDateString(),
    'review_due_on' => today()->addYear()->toDateString(),
    'references' => [['label' => 'Retirement fixture policy']],
]);
$retirementReplacement = app(CoursePublicationService::class)->publish(
    $platform,
    $retirementCourse->fresh(),
    $retirementReplacement->fresh(),
);

$governanceCourse = app(CourseDraftService::class)->createCourse($platform, 'Content Governance E2E', 'Draft khusus validasi governance.', ['Mengelola dasar konten'], 8);
$governanceVersion = $governanceCourse->currentDraftVersion;
app(AwarenessTaxonomyService::class)->syncVersion(
    $platform,
    $governanceCourse,
    $governanceVersion->id,
    [$retirementTopic->id],
    [$retirementAudience->id],
);
DB::transaction(function () use ($governanceVersion): void {
    $governanceModule = CourseModule::forceCreate(['course_version_id' => $governanceVersion->id, 'title' => 'Governance Basics', 'position' => 1]);
    $governanceItem = LearningItem::forceCreate(['course_module_id' => $governanceModule->id, 'type' => 'article', 'title' => 'Governed Content', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 90]);
    ArticleContent::forceCreate(['learning_item_id' => $governanceItem->id, 'content_html' => '<p>Konten siap setelah governance dilengkapi.</p>']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
});

$remediationLearner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Learner Remediasi E3', 'email' => 'course-remediation@e2e.local', 'password' => bcrypt('password'), 'role' => UserRole::User, 'is_active' => true]);
$blockedRemediationLearner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Learner Remediasi Terblokir E3', 'email' => 'course-remediation-blocked@e2e.local', 'password' => bcrypt('password'), 'role' => UserRole::User, 'is_active' => true]);
$completedRemediationLearner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Learner Remediasi Selesai F3', 'email' => 'course-remediation-completed@e2e.local', 'password' => bcrypt('password'), 'role' => UserRole::User, 'is_active' => true]);
$cancelledRemediationLearner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Learner Remediasi Dibatalkan F3', 'email' => 'course-remediation-cancelled@e2e.local', 'password' => bcrypt('password'), 'role' => UserRole::User, 'is_active' => true]);
$restoredAttemptLearner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Learner Attempt Dipulihkan IMP7', 'email' => 'course-attempt-restored@e2e.local', 'password' => bcrypt('password'), 'role' => UserRole::User, 'is_active' => true]);
$unassignedRemediationLearner = User::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Learner Tanpa Remediasi F3', 'email' => 'course-remediation-none@e2e.local', 'password' => bcrypt('password'), 'role' => UserRole::User, 'is_active' => true]);
$remediationSourceCourse = DB::transaction(function () use ($platform): Course {
    $source = Course::forceCreate(['code' => 'course-e2e-remediation-source', 'next_version_number' => 2, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate(['course_id' => $source->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Kesadaran Tautan Mencurigakan E3', 'description' => 'Sumber evidence Needs Attention untuk QA E3.', 'learning_objectives' => ['Memverifikasi tautan'], 'estimated_duration_minutes' => 3, 'created_by' => $platform->id]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Evaluasi Tautan', 'position' => 1]);
    $item = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Evaluasi Tautan Wajib', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60]);
    $quiz = Quiz::forceCreate(['training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null, 'title' => 'Evaluasi Tautan Wajib', 'passing_score' => 100, 'duration_minutes' => 5, 'is_active' => true]);
    $quiz->questions()->create(['position' => 1, 'question' => 'Apa tindakan aman?', 'options' => ['Klik langsung', 'Verifikasi pengirim'], 'correct_index' => 1, 'explanation' => 'Verifikasi lebih aman.']);
    QuizPlacement::forceCreate(['learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => 'module_quiz', 'base_attempt_limit' => 1, 'learner_instructions' => 'Pilih tindakan aman.']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $source->forceFill(['current_published_version_id' => $version->id])->save();

    return $source;
});
$package->courses()->attach($remediationSourceCourse->id, ['created_by' => $platform->id, 'created_at' => now()]);
$remediationSourceVersion = $remediationSourceCourse->currentPublishedVersion()->sole();
$remediationSourceItem = $remediationSourceVersion->modules()->sole()->learningItems()->sole();
$remediationQuiz = $remediationSourceItem->quizPlacement()->sole()->quiz;
$makeNeedsAttention = static function (User $targetLearner) use ($tenant, $admin, $remediationSourceCourse, $remediationSourceVersion, $remediationSourceItem, $remediationQuiz): CourseAssignment {
    $assignment = CourseAssignment::forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $targetLearner->id, 'course_id' => $remediationSourceCourse->id, 'course_version_id' => $remediationSourceVersion->id, 'assigned_by' => $admin->id, 'status' => CourseAssignmentStatus::NeedsAttention, 'assigned_at' => now()->subMinute(), 'started_at' => now()->subMinute()]);
    QuizAttempt::forceCreate(['quiz_id' => $remediationQuiz->id, 'user_id' => $targetLearner->id, 'tenant_id' => $tenant->id, 'course_assignment_id' => $assignment->id, 'learning_item_id' => $remediationSourceItem->id, 'attempt_number' => 1, 'status' => 'submitted', 'started_at' => now()->subMinute(), 'submitted_at' => now(), 'score' => 0, 'passed' => false, 'answers' => [1 => 0], 'question_order' => $remediationQuiz->questions()->pluck('id')->all(), 'option_orders' => $remediationQuiz->questions()->get()->mapWithKeys(fn ($question) => [$question->id => [0, 1]])->all()]);
    Audit::logAs($targetLearner, 'course.quiz_needs_attention', $assignment, ['learning_item_id' => $remediationSourceItem->id]);

    return $assignment;
};
$remediationSourceAssignment = $makeNeedsAttention($remediationLearner);
$blockedRemediationSourceAssignment = $makeNeedsAttention($blockedRemediationLearner);
$completedRemediationSourceAssignment = $makeNeedsAttention($completedRemediationLearner);
$cancelledRemediationSourceAssignment = $makeNeedsAttention($cancelledRemediationLearner);
$restoredAttemptAssignment = $makeNeedsAttention($restoredAttemptLearner);
$unassignedRemediationSourceAssignment = $makeNeedsAttention($unassignedRemediationLearner);
$f3Operations = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'operations-f3-e2e', 'name' => 'Operasi Keamanan F3', 'is_active' => true]);
DB::table('organizational_unit_memberships')->insert([
    'tenant_id' => $tenant->id,
    'organizational_unit_id' => $f3Operations->id,
    'user_id' => $remediationLearner->id,
    'created_at' => now(),
    'updated_at' => now(),
]);

app(CourseQuizAttemptGrantService::class)->grant(
    $admin,
    $restoredAttemptAssignment,
    $remediationSourceItem->id,
    'Alasan pemulihan IMP-7 yang tidak boleh terlihat learner.',
);
app(CourseQuizAttemptGrantService::class)->grant(
    $admin,
    $remediationSourceAssignment,
    $remediationSourceItem->id,
    'Tambahan percobaan deterministik untuk pelaporan F3.',
);
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
    (string) $tenant->id,
    (string) $remediationLearner->id,
]);
$remediationQuizPayload = app(CourseQuizRuntimeService::class)->start(
    $remediationLearner,
    $remediationSourceAssignment->fresh(),
    $remediationSourceItem->id,
);
$remediationQuestion = $remediationQuizPayload['questions'][0];
app(CourseQuizRuntimeService::class)->submit(
    $remediationLearner,
    $remediationSourceAssignment->fresh(),
    $remediationSourceItem->id,
    QuizAttempt::query()->where('course_assignment_id', $remediationSourceAssignment->id)->latest('id')->firstOrFail(),
    [$remediationQuestion['id'] => array_search('Klik langsung', $remediationQuestion['options'], true)],
);
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
    (string) $tenant->id,
    (string) $admin->id,
]);
$activeRemediation = app(CourseTargetedRemediationService::class)->assign(
    $admin,
    $remediationSourceAssignment->fresh(),
    $remediationSourceItem->id,
    $recurringCourse->id,
    'Catatan internal aktif F3 yang tidak boleh terlihat di laporan.',
);

$completedRemediation = app(CourseTargetedRemediationService::class)->assign(
    $admin,
    $completedRemediationSourceAssignment,
    $remediationSourceItem->id,
    $recurringCourse->id,
    'Catatan internal selesai F3 yang tidak boleh terlihat di laporan.',
);
$completedRemediationTarget = $completedRemediation->targetAssignment;
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
    (string) $tenant->id,
    (string) $completedRemediationLearner->id,
]);
$completedRemediationTarget->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
$completedRemediationTarget->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
    (string) $tenant->id,
    (string) $admin->id,
]);
app(CourseTargetedRemediationService::class)->reconcileLinkedCourseAssignment($completedRemediationTarget->id, $admin);
$completedRemediation = $completedRemediation->fresh();

$cancelledRemediation = app(CourseTargetedRemediationService::class)->assign(
    $admin,
    $cancelledRemediationSourceAssignment,
    $remediationSourceItem->id,
    $recurringCourse->id,
    'Catatan internal pembatalan F3 yang tidak boleh terlihat di laporan.',
);
$cancelledRemediation = app(CourseTargetedRemediationService::class)->cancel(
    $admin,
    $cancelledRemediation,
    'Pembatalan deterministik untuk pelaporan F3.',
);
$blockedTargetAssignment = CourseAssignment::forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $blockedRemediationLearner->id, 'course_id' => $recurringCourse->id, 'course_version_id' => $recurringVersion->id, 'assigned_by' => $admin->id, 'status' => CourseAssignmentStatus::Cancelled, 'assigned_at' => now()->subDay(), 'cancelled_at' => now(), 'cancelled_by' => $admin->id, 'cancellation_reason' => 'Target dibatalkan untuk QA state aman.']);
$blockedAttempt = $blockedRemediationSourceAssignment->quizAttempts()->sole();
$blockedRemediation = CourseTargetedRemediation::forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $blockedRemediationLearner->id, 'source_course_assignment_id' => $blockedRemediationSourceAssignment->id, 'source_learning_item_id' => $remediationSourceItem->id, 'source_quiz_attempt_id' => $blockedAttempt->id, 'source_course_id' => $remediationSourceCourse->id, 'source_course_version_id' => $remediationSourceVersion->id, 'target_course_id' => $recurringCourse->id, 'target_course_version_id' => $recurringVersion->id, 'target_course_assignment_id' => $blockedTargetAssignment->id, 'reason' => 'Catatan internal blocked yang tidak boleh terlihat learner.', 'status' => 'active', 'assigned_by' => $admin->id, 'assigned_at' => now()]);

$reportingLearners = collect(range(1, 5))->map(fn (int $number): User => User::create([
    'name' => "Learner Laporan F1 {$number}",
    'email' => "course-reporting-f1-{$number}@e2e.local",
    'password' => 'password',
    'role' => UserRole::User,
    'tenant_id' => $tenant->id,
    'is_active' => true,
]));
$reportingCourse = Course::forceCreate(['code' => 'course-reporting-f1-e2e', 'created_by' => $platform->id]);
$reportingVersion = CourseVersion::forceCreate([
    'course_id' => $reportingCourse->id,
    'version_number' => 1,
    'state' => 'published',
    'title' => 'Kesadaran Phishing F1',
    'learning_objectives' => [],
    'created_by' => $platform->id,
    'published_by' => $platform->id,
    'published_at' => CarbonImmutable::parse('2025-12-01 00:00:00 UTC'),
]);
$reportingCourse->forceFill(['current_published_version_id' => $reportingVersion->id])->save();
$package->courses()->attach($reportingCourse->id, ['created_by' => $platform->id, 'created_at' => now()]);
$reportAssignment = static function (int $learnerIndex, string $status, string $assignedAt, ?string $completedAt = null, ?string $cancelledAt = null) use ($tenant, $admin, $reportingCourse, $reportingVersion, $reportingLearners): CourseAssignment {
    return CourseAssignment::forceCreate([
        'tenant_id' => $tenant->id,
        'learner_id' => $reportingLearners[$learnerIndex]->id,
        'course_id' => $reportingCourse->id,
        'course_version_id' => $reportingVersion->id,
        'assigned_by' => $admin->id,
        'status' => $status,
        'assigned_at' => CarbonImmutable::parse($assignedAt),
        'started_at' => $status === 'assigned' ? null : CarbonImmutable::parse($assignedAt)->addHour(),
        'completed_at' => $completedAt === null ? null : CarbonImmutable::parse($completedAt),
        'cancelled_at' => $cancelledAt === null ? null : CarbonImmutable::parse($cancelledAt),
        'cancelled_by' => $cancelledAt === null ? null : $admin->id,
        'cancellation_reason' => $cancelledAt === null ? null : 'Siklus dibatalkan untuk fixture F1.',
    ]);
};
$reportAssignment(0, 'completed', '2026-01-01 00:00:00 UTC', '2026-01-05 10:00:00 UTC');
$reportAssignment(0, 'completed', '2026-01-20 09:00:00 UTC', '2026-01-25 10:00:00 UTC');
$reportAssignment(1, 'in_progress', '2026-01-10 09:00:00 UTC');
$reportAssignment(2, 'needs_attention', '2026-01-12 09:00:00 UTC');
$reportAssignment(3, 'cancelled', '2026-01-15 09:00:00 UTC', cancelledAt: '2026-01-16 09:00:00 UTC');
$reportAssignment(4, 'completed', '2026-01-25 09:00:00 UTC', '2026-02-05 09:00:00 UTC');
$package->courses()->detach($reportingCourse->id);

$f2Learners = collect([
    ['name' => 'Ayu Program F2', 'email' => 'course-reporting-f2-ayu@e2e.local'],
    ['name' => 'Bima Program F2', 'email' => 'course-reporting-f2-bima@e2e.local'],
    ['name' => 'Citra Program F2', 'email' => 'course-reporting-f2-citra@e2e.local'],
])->map(fn (array $attributes): User => User::create([
    ...$attributes, 'password' => 'password', 'role' => UserRole::User,
    'tenant_id' => $tenant->id, 'is_active' => true,
]));
$f2Finance = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'finance-f2-e2e', 'name' => 'Finance F2', 'is_active' => true]);
$f2Operations = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'operations-f2-e2e', 'name' => 'Operations F2', 'is_active' => true]);
foreach ($f2Learners as $member) {
    DB::table('organizational_unit_memberships')->insert([
        'tenant_id' => $tenant->id, 'organizational_unit_id' => $f2Finance->id, 'user_id' => $member->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}
$f2Taxonomy = collect([
    'security' => ['code' => 'security-basics-f2-e2e', 'name' => 'Security Basics F2'],
    'phishing' => ['code' => 'phishing-f2-e2e', 'name' => 'Phishing F2'],
    'data' => ['code' => 'data-handling-f2-e2e', 'name' => 'Data Handling F2'],
])->map(fn (array $attributes) => app(AwarenessTaxonomyService::class)->createTopic($platform, $attributes));
$makeF2Course = static function (string $code, string $title, array $topicIds) use ($platform, $package): array {
    $course = Course::forceCreate(['code' => $code, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => $title,
        'learning_objectives' => ['Menerapkan perilaku aman'], 'created_by' => $platform->id,
    ]);
    $version->awarenessTopics()->attach($topicIds);
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('course', 'version');
};
$f2Courses = collect([
    $makeF2Course('course-reporting-f2-security', 'Fondasi Keamanan F2', [$f2Taxonomy['security']->id, $f2Taxonomy['phishing']->id]),
    $makeF2Course('course-reporting-f2-data', 'Perlindungan Data F2', [$f2Taxonomy['data']->id]),
]);
$completeF2Assignment = static function (CourseAssignment $assignment) use ($tenant, $admin): void {
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
        (string) $tenant->id, (string) $assignment->learner_id,
    ]);
    $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    $assignment->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        (string) $tenant->id, (string) $admin->id,
    ]);
};
$inProgressF2Assignment = static function (CourseAssignment $assignment) use ($tenant, $admin): void {
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
        (string) $tenant->id, (string) $assignment->learner_id,
    ]);
    $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        (string) $tenant->id, (string) $admin->id,
    ]);
};
$existingF2 = app(CourseAssignmentService::class)->create($admin, $f2Learners[0]->id, $f2Courses[0]['course']->id);
$completeF2Assignment($existingF2);
$f2ServerNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
$f2Program = app(AwarenessProgramService::class)->create($admin, [
    'name' => 'Program Ketahanan F2',
    'description' => 'Golden dataset Program, unit organisasi, dan topik untuk QA F2.',
    'target_type' => 'organizational_units',
    'organizational_unit_ids' => [$f2Finance->id],
    'completion_policy' => AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value,
    'start_at' => $f2ServerNow->addSeconds(3),
    'due_at' => $f2ServerNow->addSeconds(4),
], $f2Courses->pluck('course.id')->all());
$f2Program = app(AwarenessProgramService::class)->schedule($admin, $f2Program);
$f2ConflictingVersion = CourseVersion::forceCreate([
    'course_id' => $f2Courses[1]['course']->id, 'version_number' => 2, 'state' => 'draft',
    'title' => 'Perlindungan Data F2 v2', 'learning_objectives' => ['Menerapkan perilaku aman'],
    'created_by' => $platform->id,
]);
$f2ConflictingVersion->awarenessTopics()->attach([$f2Taxonomy['data']->id]);
$f2ConflictingVersion->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
$f2Courses[1]['course']->forceFill(['current_published_version_id' => $f2ConflictingVersion->id])->save();
$f2ConflictAssignment = app(CourseAssignmentService::class)->create($admin, $f2Learners[2]->id, $f2Courses[1]['course']->id);
$inProgressF2Assignment($f2ConflictAssignment);
usleep(3_200_000);
$f2Program = app(AwarenessProgramService::class)->reconcile($admin, $f2Program->fresh());
$f2Resolutions = $f2Program->assignmentResolutions()->with('assignment')->get()->keyBy(fn ($resolution): string => $resolution->learner_id.'-'.$resolution->course_id);
$completeF2Assignment($f2Resolutions[$f2Learners[0]->id.'-'.$f2Courses[1]['course']->id]->assignment);
$completeF2Assignment($f2Resolutions[$f2Learners[1]->id.'-'.$f2Courses[0]['course']->id]->assignment);
$inProgressF2Assignment($f2Resolutions[$f2Learners[1]->id.'-'.$f2Courses[1]['course']->id]->assignment);
$inProgressF2Assignment($f2Resolutions[$f2Learners[2]->id.'-'.$f2Courses[0]['course']->id]->assignment);
DB::table('organizational_unit_memberships')
    ->where('tenant_id', $tenant->id)->where('user_id', $f2Learners[2]->id)
    ->update(['organizational_unit_id' => $f2Operations->id, 'updated_at' => now()]);
$f2Finance->update(['name' => 'Keuangan F2 Saat Ini']);

$dashboardTenant = Tenant::create(['name' => 'E2E Learner Dashboard', 'slug' => 'learner-dashboard-e2e', 'status' => 'active']);
$dashboardTenant->forceFill(['onboarding_completed_at' => now()])->save();
$dashboardAdmin = User::create([
    'name' => 'Dashboard Tenant Admin',
    'email' => 'dashboard-admin@e2e.local',
    'password' => 'password',
    'role' => UserRole::TenantAdmin,
    'tenant_id' => $dashboardTenant->id,
    'is_active' => true,
]);
$dashboardActiveLearner = User::create(['name' => 'Ayu Dashboard', 'email' => 'dashboard-active@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $dashboardTenant->id, 'is_active' => true]);
$dashboardEmptyLearner = User::create(['name' => 'Bima Dashboard', 'email' => 'dashboard-empty@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $dashboardTenant->id, 'is_active' => true]);
$dashboardAttentionLearner = User::create(['name' => 'Citra Dashboard', 'email' => 'dashboard-attention@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $dashboardTenant->id, 'is_active' => true]);
Subscription::create(['tenant_id' => $dashboardTenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);

$dashboardHistoryCourse = Course::forceCreate(['code' => 'dashboard-history-e2e', 'created_by' => $platform->id]);
$dashboardHistoryVersion = CourseVersion::forceCreate([
    'course_id' => $dashboardHistoryCourse->id,
    'version_number' => 1,
    'state' => 'draft',
    'title' => 'Siklus Keamanan Berkala',
    'description' => 'Course ringkas untuk bukti riwayat siklus learner.',
    'learning_objectives' => ['Mengulang kebiasaan keamanan secara berkala'],
    'created_by' => $platform->id,
]);
$dashboardHistoryModule = CourseModule::forceCreate([
    'course_version_id' => $dashboardHistoryVersion->id,
    'title' => 'Pengingat Utama',
    'position' => 1,
]);
$dashboardHistoryItem = DB::transaction(function () use ($dashboardHistoryModule): LearningItem {
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $item = LearningItem::forceCreate([
        'course_module_id' => $dashboardHistoryModule->id,
        'type' => 'article',
        'title' => 'Tinjau Kebiasaan Aman',
        'position' => 1,
        'is_required' => true,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Tinjau kembali kebiasaan keamanan Anda.</p>']);

    return $item;
});
DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
DB::statement('SET CONSTRAINTS ALL DEFERRED');
$dashboardHistoryVersion->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
$dashboardHistoryCourse->forceFill(['current_published_version_id' => $dashboardHistoryVersion->id])->save();
$package->courses()->attach($dashboardHistoryCourse->id, ['created_by' => $platform->id, 'created_at' => now()]);
$dashboardHistoryAssignmentIds = [];
foreach (range(1, 2) as $cycle) {
    $historyAssignment = app(CourseAssignmentService::class)->create($dashboardAdmin, $dashboardActiveLearner->id, $dashboardHistoryCourse->id);
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
        (string) $dashboardTenant->id,
        (string) $dashboardActiveLearner->id,
    ]);
    app(CourseCompletionService::class)->completeArticle($dashboardActiveLearner, $historyAssignment, $dashboardHistoryItem->id);
    $dashboardHistoryAssignmentIds[] = $historyAssignment->id;
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        (string) $dashboardTenant->id,
        (string) $dashboardAdmin->id,
    ]);
}

$dashboardActiveAssignment = app(CourseAssignmentService::class)->create($dashboardAdmin, $dashboardActiveLearner->id, $course->id);
$dashboardFirstItem = LearningItem::query()
    ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
    ->where('course_modules.course_version_id', $dashboardActiveAssignment->course_version_id)
    ->orderBy('course_modules.position')
    ->orderBy('learning_items.position')
    ->select('learning_items.*')
    ->firstOrFail();
CourseItemCompletion::forceCreate([
    'course_assignment_id' => $dashboardActiveAssignment->id,
    'tenant_id' => $dashboardTenant->id,
    'learning_item_id' => $dashboardFirstItem->id,
    'completion_method' => 'article',
    'completed_at' => now(),
]);
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
    (string) $dashboardTenant->id,
    (string) $dashboardActiveLearner->id,
]);
$dashboardActiveAssignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
    (string) $dashboardTenant->id,
    (string) $dashboardAdmin->id,
]);

app(LearningPathAssignmentService::class)->assign(
    $dashboardAdmin,
    $dashboardActiveLearner->id,
    $overlapPath->id,
    AwarenessProgramCompletionPolicy::AcceptExistingCompletion,
);
$dashboardUnit = OrganizationalUnit::create(['tenant_id' => $dashboardTenant->id, 'code' => 'dashboard-learners-e2e', 'name' => 'Tim Dashboard', 'is_active' => true]);
DB::table('organizational_unit_memberships')->insert([
    'tenant_id' => $dashboardTenant->id,
    'organizational_unit_id' => $dashboardUnit->id,
    'user_id' => $dashboardActiveLearner->id,
    'created_at' => now(),
    'updated_at' => now(),
]);
$dashboardServerNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
$dashboardProgram = app(AwarenessProgramService::class)->create($dashboardAdmin, [
    'name' => 'Program Kesadaran Bulanan',
    'description' => 'Program khusus bukti Dashboard learner.',
    'target_type' => 'organizational_units',
    'organizational_unit_ids' => [$dashboardUnit->id],
    'completion_policy' => AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value,
    'start_at' => $dashboardServerNow->addSeconds(3),
    'due_at' => $dashboardServerNow->addDays(7),
], [$course->id]);
$dashboardProgram = app(AwarenessProgramService::class)->schedule($dashboardAdmin, $dashboardProgram);
usleep(3_100_000);
$dashboardProgram = app(AwarenessProgramService::class)->reconcile($dashboardAdmin, $dashboardProgram->refresh());

$dashboardAttentionAssignment = CourseAssignment::forceCreate([
    'tenant_id' => $dashboardTenant->id,
    'learner_id' => $dashboardAttentionLearner->id,
    'course_id' => $remediationSourceCourse->id,
    'course_version_id' => $remediationSourceVersion->id,
    'assigned_by' => $dashboardAdmin->id,
    'status' => CourseAssignmentStatus::NeedsAttention,
    'assigned_at' => now()->subMinute(),
    'started_at' => now()->subMinute(),
]);
QuizAttempt::forceCreate([
    'quiz_id' => $remediationQuiz->id,
    'user_id' => $dashboardAttentionLearner->id,
    'tenant_id' => $dashboardTenant->id,
    'course_assignment_id' => $dashboardAttentionAssignment->id,
    'learning_item_id' => $remediationSourceItem->id,
    'attempt_number' => 1,
    'status' => 'submitted',
    'started_at' => now()->subMinutes(2),
    'submitted_at' => now()->subMinute(),
    'score' => 0,
    'passed' => false,
    'answers' => [$remediationQuiz->questions()->value('id') => 0],
    'question_order' => $remediationQuiz->questions()->pluck('id')->all(),
    'option_orders' => $remediationQuiz->questions()->get()->mapWithKeys(fn ($question) => [$question->id => [0, 1]])->all(),
]);

$dashboardPausedTenant = Tenant::create(['name' => 'E2E Dashboard Paused', 'slug' => 'learner-dashboard-paused-e2e', 'status' => 'active']);
$dashboardPausedTenant->forceFill(['onboarding_completed_at' => now()])->save();
$dashboardPausedAdmin = User::create(['name' => 'Dashboard Paused Admin', 'email' => 'dashboard-paused-admin@e2e.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'tenant_id' => $dashboardPausedTenant->id, 'is_active' => true]);
$dashboardPausedLearner = User::create(['name' => 'Dewi Dashboard', 'email' => 'dashboard-paused@e2e.local', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $dashboardPausedTenant->id, 'is_active' => true]);
$dashboardPausedSubscription = Subscription::create(['tenant_id' => $dashboardPausedTenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
$dashboardPausedAssignment = app(CourseAssignmentService::class)->create($dashboardPausedAdmin, $dashboardPausedLearner->id, $course->id);
CourseItemCompletion::forceCreate([
    'course_assignment_id' => $dashboardPausedAssignment->id,
    'tenant_id' => $dashboardPausedTenant->id,
    'learning_item_id' => $dashboardFirstItem->id,
    'completion_method' => 'article',
    'completed_at' => now(),
]);
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
    (string) $dashboardPausedTenant->id,
    (string) $dashboardPausedLearner->id,
]);
$dashboardPausedAssignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()->subHour()])->save();
DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
    (string) $dashboardPausedTenant->id,
    (string) $dashboardPausedAdmin->id,
]);
$dashboardPausedSubscription->forceFill(['ends_at' => now()->subMinute()])->save();

$metadata = [
    'platformEmail' => $platform->email,
    'adminEmail' => $admin->email,
    'emptyAdminEmail' => $emptyAdmin->email,
    'learnerEmail' => $learner->email,
    'dashboardActiveLearnerEmail' => $dashboardActiveLearner->email,
    'dashboardEmptyLearnerEmail' => $dashboardEmptyLearner->email,
    'dashboardAttentionLearnerEmail' => $dashboardAttentionLearner->email,
    'dashboardPausedLearnerEmail' => $dashboardPausedLearner->email,
    'dashboardProgramName' => $dashboardProgram->name,
    'dashboardPathName' => $overlapPath->name,
    'dashboardRecurringCourseTitle' => $dashboardHistoryVersion->title,
    'dashboardHistoryAssignmentIds' => $dashboardHistoryAssignmentIds,
    'entitlementHistoryLearnerEmail' => $reportingLearners[0]->email,
    'cancelledHistoryLearnerEmail' => $reportingLearners[3]->email,
    'runtimeJourneyLearnerEmail' => $runtimeJourneyLearner->email,
    'runtimeJourneyLearnerName' => $runtimeJourneyLearner->name,
    'runtimeJourneyCourseTitle' => $runtimeJourneyVersion->title,
    'runtimeJourneyVideoItemId' => $runtimeJourneyItems['video'],
    'runtimeJourneyQuizItemId' => $runtimeJourneyItems['quiz'],
    'organizationLearnerId' => $learner->id,
    'programFinanceUnitId' => $programFinance->id,
    'programHrUnitId' => $programHr->id,
    'programRecurringUnitId' => $programRecurring->id,
    'programBlockedUnitId' => $programBlocked->id,
    'programRecurringUnitName' => $programRecurring->name,
    'programBlockedUnitName' => $programBlocked->name,
    'foreignOrganizationUnitId' => $foreignOrganizationUnit->id,
    'password' => 'password',
    'courseId' => $course->id,
    'existingAssignmentId' => $existingAssignment->id,
    'recurringLearnerEmail' => $recurringLearner->email,
    'blockedProgramLearnerEmail' => $blockedProgramLearner->email,
    'pathCatalogueId' => $pathCatalogue->id,
    'pathCatalogueName' => $pathCatalogue->name,
    'overlapPathName' => $overlapPath->name,
    'overlapPathCode' => $overlapPath->code,
    'pathSnapshotName' => $historicalPathAssignment->path_name_snapshot,
    'pathFreshLearnerEmail' => $pathFreshLearner->email,
    'pathHistoricalLearnerEmail' => $pathHistoricalLearner->email,
    'pathHistoricalAssignmentId' => $historicalPathAssignment->id,
    'pathRequireFreshLearnerEmail' => $pathRequireFreshLearner->email,
    'pathRequireFreshAssignmentId' => $requireFreshPathAssignment->id,
    'pathBlockedLearnerEmail' => $pathBlockedLearner->email,
    'pathBlockedAssignmentId' => $blockedPathAssignment->id,
    'pathCancelledLearnerEmail' => $pathCancelledLearner->email,
    'pathCancelledAssignmentId' => $cancelledPathAssignment->id,
    'remediationLearnerEmail' => $remediationLearner->email,
    'remediationUnassignedLearnerEmail' => $unassignedRemediationLearner->email,
    'remediationBlockedLearnerEmail' => $blockedRemediationLearner->email,
    'remediationCompletedLearnerEmail' => $completedRemediationLearner->email,
    'restoredAttemptLearnerEmail' => $restoredAttemptLearner->email,
    'restoredAttemptAssignmentId' => $restoredAttemptAssignment->id,
    'remediationSourceAssignmentId' => $remediationSourceAssignment->id,
    'remediationSourceCourseId' => $remediationSourceCourse->id,
    'remediationSourceItemId' => $remediationSourceItem->id,
    'remediationTargetCourseId' => $recurringCourse->id,
    'remediationBlockedId' => $blockedRemediation->id,
    'reportingF3From' => now('UTC')->subDay()->toDateString(),
    'reportingF3To' => now('UTC')->addDay()->toDateString(),
    'reportingF3PathName' => $historicalPathAssignment->path_name_snapshot,
    'reportingF3PathCurrentName' => $pathCatalogue->name,
    'reportingF3SourceCourseTitle' => $remediationSourceVersion->title,
    'reportingF3QuizTitle' => $remediationSourceItem->title,
    'reportingF3TargetCourseTitle' => $recurringVersion->title,
    'reportingF3OperationsUnitId' => $f3Operations->id,
    'reportingF3OperationsUnitName' => $f3Operations->name,
    'reportingF3AttentionLearnerName' => $remediationLearner->name,
    'reportingF3AttentionAssignmentId' => $remediationSourceAssignment->id,
    'reportingF3ActiveRemediationId' => $activeRemediation->id,
    'reportingF3CompletedRemediationId' => $completedRemediation->id,
    'reportingF3CancelledRemediationId' => $cancelledRemediation->id,
    'reportingF3NoRemediationAssignmentId' => $unassignedRemediationSourceAssignment->id,
    'reportingCourseId' => $reportingCourse->id,
    'reportingCourseTitle' => $reportingVersion->title,
    'reportingFrom' => '2026-01-01',
    'reportingTo' => '2026-01-31',
    'reportingF2ProgramId' => $f2Program->id,
    'reportingF2ProgramName' => $f2Program->name,
    'reportingF2HistoricalUnitId' => $f2Finance->id,
    'reportingF2HistoricalUnitName' => 'Finance F2',
    'reportingF2CurrentFinanceName' => $f2Finance->fresh()->name,
    'reportingF2CurrentOperationsId' => $f2Operations->id,
    'reportingF2CurrentOperationsName' => $f2Operations->name,
    'reportingF2TopicCode' => $f2Taxonomy['security']->code,
    'reportingF2TopicName' => $f2Taxonomy['security']->name,
    'reportingF2From' => $f2ServerNow->subDay()->toDateString(),
    'reportingF2To' => $f2ServerNow->addDay()->toDateString(),
    'recurringCourseId' => $recurringCourse->id,
    'recurringVersionId' => $recurringVersion->id,
    'recurringItemId' => $recurringItem->id,
    'articleItemId' => $items['article'],
    'videoItemId' => $items['video'],
    'quizItemId' => $items['quiz'],
    'previewVersionId' => $previewVersion->id,
    'previewArticleItemId' => $previewItems['article'],
    'previewVideoItemId' => $previewItems['video'],
    'previewQuizItemId' => $previewItems['quiz'],
    'awarenessCourseId' => $awarenessCourse->id,
    'awarenessVersionId' => $awarenessCourse->current_draft_version_id,
    'governanceCourseId' => $governanceCourse->id,
    'governanceVersionId' => $governanceVersion->id,
    'historicalGovernanceCourseId' => $course->id,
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
    'caseSequentialItemId' => $caseSequential['item']->id,
    'caseSequentialArticleItemId' => $caseSequential['article']->id,
    'caseRuntimeItemId' => $caseRuntime['item']->id,
    'caseRuntimeSceneId' => $caseRuntime['scene']->id,
    'caseRuntimePoorOptionId' => $caseRuntimePoorOption->id,
    'validLegacyCaseStudyId' => $validLegacy->id,
    'invalidLegacyCaseStudyId' => $invalidLegacy->id,
    'retirementCourseId' => $retirementCourse->id,
    'retirementAssignmentId' => $retirementAssignment->id,
    'retirementItemId' => $retirementItem->id,
    'retirementLearnerEmail' => $retirementLearner->email,
    'retirementPinnedVersionId' => $retirementPinnedVersion->id,
    'retirementPinnedVersionNumber' => $retirementPinnedVersion->version_number,
    'retirementCurrentPublishedVersionId' => $retirementReplacement->id,
    'retirementCurrentPublishedVersionNumber' => $retirementReplacement->version_number,
    'previewBaselineCounts' => $runtimeCounts(),
];
if (! is_dir(dirname($fixturePath)) && ! mkdir(dirname($fixturePath), 0755, true) && ! is_dir(dirname($fixturePath))) {
    throw new RuntimeException('Unable to create Course QA fixture directory.');
}
file_put_contents($fixturePath, json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
fwrite(STDOUT, json_encode([
    'database' => $identity['runtime']['database'],
    'runtime_role' => $identity['runtime']['user'],
    'owner_database' => $identity['owner']['database'],
    'owner_role' => $identity['owner']['user'],
], JSON_THROW_ON_ERROR).PHP_EOL);

<?php

use App\Models\User;
use App\Services\CourseAuthoringService;
use App\Services\CourseDraftService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$identity = CourseTestDatabaseIdentity::assert();
if ($identity['runtime']['user'] !== 'awareness_app') {
    throw new RuntimeException('Course retirement browser tests require the awareness_app runtime role.');
}

DB::setDefaultConnection('pgsql_owner');
$platform = User::factory()->superAdmin()->create([
    'name' => 'Course Retirement E2E Admin',
    'email' => 'course-retirement-'.bin2hex(random_bytes(6)).'@example.test',
    'password' => 'course-retirement-e2e-password',
]);
$drafts = app(CourseDraftService::class);
$course = $drafts->createCourse($platform, 'Course Retirement E2E');
$version = $course->currentDraftVersion;
$module = app(CourseAuthoringService::class)->createModule($platform, $course, ['title' => 'Riwayat Modul']);
app(CourseAuthoringService::class)->createLearningItem($platform, $course->fresh(), $module->id, [
    'type' => 'article',
    'title' => 'Riwayat Artikel',
    'is_required' => true,
    'estimated_duration_seconds' => 60,
    'content_html' => '<p>Konten historis tetap tersedia.</p>',
]);

$fixture = [
    'course_id' => $course->id,
    'platform_email' => $platform->email,
    'password' => 'course-retirement-e2e-password',
    'draft_version_id' => $version->id,
];
$path = dirname(__DIR__, 2).'/report_artifacts/course-final-qa/retirement-admin-fixture.json';
if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0777, true) && ! is_dir(dirname($path))) {
    throw new RuntimeException('Unable to create the Course retirement browser artifact directory.');
}
if (file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false) {
    throw new RuntimeException('Unable to write the Course retirement browser fixture.');
}

fwrite(STDOUT, json_encode([
    'database' => $identity['runtime']['database'],
    'runtime_role' => $identity['runtime']['user'],
    'course_id' => $course->id,
], JSON_THROW_ON_ERROR).PHP_EOL);

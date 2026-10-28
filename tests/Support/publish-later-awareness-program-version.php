<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);
DB::setDefaultConnection('pgsql_owner');

$programId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if (! $programId) {
    throw new InvalidArgumentException('A valid Awareness Program ID is required.');
}

$result = DB::transaction(function () use ($programId): array {
    $item = DB::table('awareness_program_courses')->where('awareness_program_id', $programId)->orderBy('position')->lockForUpdate()->first();
    if (! $item || ! $item->course_version_id) {
        throw new RuntimeException('The scheduled Awareness Program Course pin was not found.');
    }
    $course = DB::table('courses')->where('id', $item->course_id)->lockForUpdate()->first();
    $pinned = DB::table('course_versions')->where('id', $item->course_version_id)->first();
    $nextNumber = (int) DB::table('course_versions')->where('course_id', $course->id)->max('version_number') + 1;
    $versionId = DB::table('course_versions')->insertGetId([
        'course_id' => $course->id,
        'version_number' => $nextNumber,
        'state' => 'published',
        'title' => $pinned->title.' — publikasi berikutnya',
        'description' => $pinned->description,
        'learning_objectives' => $pinned->learning_objectives,
        'created_by' => $pinned->created_by,
        'published_by' => $pinned->created_by,
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('courses')->where('id', $course->id)->update(['current_published_version_id' => $versionId, 'updated_at' => now()]);

    $preservedPin = DB::table('awareness_program_courses')->where('id', $item->id)->value('course_version_id');
    if ((int) $preservedPin !== (int) $pinned->id) {
        throw new RuntimeException('A later Course publication changed the Awareness Program pin.');
    }

    return ['program_id' => $programId, 'pinned_version_id' => (int) $pinned->id, 'later_version_id' => $versionId];
});

fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL);

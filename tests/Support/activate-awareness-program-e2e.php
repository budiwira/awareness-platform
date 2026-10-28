<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);

$programId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if (! $programId) {
    throw new InvalidArgumentException('A valid Awareness Program ID is required.');
}

$owner = DB::connection('pgsql_owner');
$program = $owner->table('awareness_programs')->where('id', $programId)->where('status', 'scheduled')->first();
if (! $program) {
    throw new RuntimeException('The scheduled Awareness Program was not found.');
}
$programCourse = $owner->table('awareness_program_courses')->where('awareness_program_id', $programId)->orderBy('position')->first();
$learner = $owner->table('users')->where('tenant_id', $program->tenant_id)->where('email', 'course-case-learner@e2e.local')->first();
if (! $programCourse || ! $learner) {
    throw new RuntimeException('The controlled version-conflict fixture is incomplete.');
}
$currentVersionId = $owner->table('courses')->where('id', $programCourse->course_id)->value('current_published_version_id');
if (! $currentVersionId || (int) $currentVersionId === (int) $programCourse->course_version_id) {
    throw new RuntimeException('The controlled version-conflict fixture is incomplete.');
}

$owner->table('course_assignments')->insert([
    'tenant_id' => $program->tenant_id,
    'learner_id' => $learner->id,
    'course_id' => $programCourse->course_id,
    'course_version_id' => $currentVersionId,
    'assigned_by' => $program->scheduled_by,
    'status' => 'assigned',
    'assigned_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);

$owner->statement('ALTER TABLE awareness_programs DISABLE TRIGGER USER');
try {
    $owner->table('awareness_programs')->where('id', $programId)->update(['start_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '1 second'"), 'updated_at' => now()]);
} finally {
    $owner->statement('ALTER TABLE awareness_programs ENABLE TRIGGER USER');
}

DB::setDefaultConnection('pgsql');
$status = Artisan::call('awareness-programs:reconcile');
if ($status !== 0) {
    throw new RuntimeException(Artisan::output());
}

$summary = $owner->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $programId)
    ->selectRaw('outcome, count(*) as aggregate')->groupBy('outcome')->pluck('aggregate', 'outcome');
fwrite(STDOUT, json_encode([
    'program_id' => $programId,
    'status' => $owner->table('awareness_programs')->where('id', $programId)->value('status'),
    'created' => (int) ($summary['created'] ?? 0),
    'reused' => (int) ($summary['reused'] ?? 0),
    'blocked' => (int) ($summary['blocked'] ?? 0),
], JSON_THROW_ON_ERROR).PHP_EOL);

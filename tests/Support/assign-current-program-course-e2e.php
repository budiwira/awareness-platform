<?php

use App\Models\User;
use App\Services\CourseAssignmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);

$programId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
$learnerEmail = filter_var($argv[2] ?? null, FILTER_VALIDATE_EMAIL);
if (! $programId || ! $learnerEmail) {
    throw new InvalidArgumentException('A valid Program ID and learner email are required.');
}

$owner = DB::connection('pgsql_owner');
$program = $owner->table('awareness_programs')->where('id', $programId)->where('status', 'scheduled')->first();
$programCourse = $owner->table('awareness_program_courses')->where('awareness_program_id', $programId)->orderBy('position')->first();
$learner = $owner->table('users')->where('tenant_id', $program?->tenant_id)->where('email', $learnerEmail)->first();
if (! $program || ! $programCourse || ! $learner) {
    throw new RuntimeException('The scheduled Program assignment fixture is incomplete.');
}
$currentVersionId = $owner->table('courses')->where('id', $programCourse->course_id)->value('current_published_version_id');
if (! $currentVersionId || (int) $currentVersionId === (int) $programCourse->course_version_id) {
    throw new RuntimeException('A later current CourseVersion is required for the controlled conflict.');
}

DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [$program->tenant_id, $program->scheduled_by]);
$actor = User::query()->findOrFail((int) $program->scheduled_by);
$assignment = app(CourseAssignmentService::class)->create($actor, (int) $learner->id, (int) $programCourse->course_id);

fwrite(STDOUT, json_encode([
    'assignment_id' => $assignment->id,
    'course_version_id' => $assignment->course_version_id,
    'pinned_version_id' => (int) $programCourse->course_version_id,
], JSON_THROW_ON_ERROR).PHP_EOL);

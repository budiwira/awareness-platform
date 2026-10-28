<?php

use App\Models\AwarenessProgram;
use App\Models\CourseAssignment;
use App\Models\User;
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\OrganizationalUnitService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'program-worker-env-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create worker environment file.');
}
$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));
try {
    $app->make(Kernel::class)->bootstrap();
} finally {
    unlink($environmentFile);
}
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);

[$operation, $tenantId, $actorId, $programId, $courseIdsJson, $readyPath] = array_slice($argv, 1);
$learnerId = isset($argv[7]) ? (int) $argv[7] : 0;
$unitId = isset($argv[8]) ? (int) $argv[8] : 0;
$releasePath = $argv[9] ?? null;
if ($operation === 'complete_assignment') {
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [$tenantId, $learnerId]);
    $actor = User::query()->findOrFail($learnerId);
} else {
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [$tenantId, $actorId]);
    $actor = User::query()->findOrFail((int) $actorId);
}
$program = AwarenessProgram::query()->findOrFail((int) $programId);
$courseIds = json_decode($courseIdsJson, true, flags: JSON_THROW_ON_ERROR);
file_put_contents($readyPath, 'ready');
if ($releasePath !== null) {
    $deadline = microtime(true) + 10;
    while (! is_file($releasePath) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    if (! is_file($releasePath)) {
        throw new RuntimeException('Concurrency worker release timed out.');
    }
}

try {
    $result = match ($operation) {
        'schedule' => app(AwarenessProgramService::class)->schedule($actor, $program),
        'edit' => app(AwarenessProgramService::class)->updateDraft($actor, $program, [
            'name' => 'Nama hasil race', 'description' => 'Edit terserialisasi.',
            'start_at' => $program->start_at, 'due_at' => $program->due_at,
        ], $courseIds),
        'courses' => app(AwarenessProgramService::class)->updateDraft($actor, $program, [
            'name' => $program->name, 'description' => $program->description,
            'start_at' => $program->start_at, 'due_at' => $program->due_at,
        ], array_reverse($courseIds)),
        'reconcile' => app(AwarenessProgramService::class)->reconcile($actor, $program),
        'cancel' => app(AwarenessProgramService::class)->cancel($actor, $program, 'Race lifecycle tervalidasi.'),
        'direct_assign' => app(CourseAssignmentService::class)->create($actor, $learnerId, (int) $courseIds[0]),
        'complete_assignment' => (function () use ($actor, $tenantId, $learnerId, $courseIds): CourseAssignment {
            $assignment = CourseAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('learner_id', $learnerId)
                ->where('course_id', (int) $courseIds[0])
                ->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])
                ->oldest('id')
                ->firstOrFail();
            $itemId = (int) DB::table('learning_items')
                ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
                ->where('course_modules.course_version_id', $assignment->course_version_id)
                ->where('learning_items.type', 'article')
                ->orderByDesc('learning_items.position')
                ->value('learning_items.id');
            app(CourseCompletionService::class)->completeArticle($actor, $assignment, $itemId);

            return $assignment->refresh();
        })(),
        'move_unit' => app(OrganizationalUnitService::class)->assign($actor, $learnerId, $unitId),
        default => throw new InvalidArgumentException('Unknown operation.'),
    };
    echo json_encode([
        'status' => 'ok',
        'program_status' => $result instanceof AwarenessProgram ? $result->status->value : null,
    ], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 'conflict', 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR));
    exit(1);
}

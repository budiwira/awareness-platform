<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Models\AwarenessProgram;
use App\Models\Course;
use App\Models\LearningPath;
use App\Models\User;
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use App\Services\CourseRetirementService;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'path-assignment-worker-env-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create a temporary worker environment file.');
}
$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));
try {
    $app->make(Kernel::class)->bootstrap();
} finally {
    unlink($environmentFile);
}

CourseTestDatabaseIdentity::assert(requireApplicationRole: true);
[$operation, $tenantId, $actorId, $role, $fixtureJson, $argumentsJson, $readyPath, $applicationName] = array_slice($argv, 1);
$fixture = json_decode($fixtureJson, true, flags: JSON_THROW_ON_ERROR);
$arguments = json_decode($argumentsJson, true, flags: JSON_THROW_ON_ERROR);

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [$applicationName, $tenantId, $actorId, $role]);
    $actor = User::query()->findOrFail((int) $actorId);
    file_put_contents($readyPath, 'ready');

    $result = match ($operation) {
        'path-assign' => (function () use ($actor, $fixture): array {
            $assignment = app(LearningPathAssignmentService::class)->assign($actor, (int) $fixture['learnerId'], (int) $fixture['pathId'], AwarenessProgramCompletionPolicy::RequireFreshCompletion);

            return ['status' => 'ok', 'path_assignment_id' => $assignment->id];
        })(),
        'direct-assign' => (function () use ($actor, $fixture): array {
            $assignment = app(CourseAssignmentService::class)->create($actor, (int) $fixture['learnerId'], (int) $fixture['courseId']);

            return ['status' => 'ok', 'course_assignment_id' => $assignment->id];
        })(),
        'program-reconcile' => (function () use ($actor, $fixture): array {
            $program = app(AwarenessProgramService::class)->reconcile($actor, AwarenessProgram::query()->findOrFail((int) $fixture['programId']));

            return ['status' => 'ok', 'program_status' => $program->status->value];
        })(),
        'path-sync' => (function () use ($actor, $fixture, $arguments): array {
            $path = app(LearningPathService::class)->syncCourses($actor, LearningPath::query()->findOrFail((int) $fixture['pathId']), $arguments['entries']);

            return ['status' => 'ok', 'positions' => $path->courseEntries()->orderBy('position')->pluck('course_id')->all()];
        })(),
        'path-edit' => DB::transaction(function () use ($actor, $fixture, $arguments): array {
            $service = app(LearningPathService::class);
            $path = LearningPath::query()->findOrFail((int) $fixture['pathId']);
            $service->updateMetadata($actor, $path, [
                'name' => $arguments['name'],
                'description' => $arguments['description'],
            ]);
            $path = $service->syncCourses($actor, $path, $arguments['entries']);

            return [
                'status' => 'ok',
                'name' => $path->name,
                'positions' => $path->courseEntries()->orderBy('position')->pluck('course_id')->all(),
            ];
        }),
        'course-retire' => (function () use ($actor, $fixture): array {
            $course = app(CourseRetirementService::class)->retire($actor, Course::query()->findOrFail((int) $fixture['courseId']), 'Race E retirement.');

            return ['status' => 'ok', 'retired' => $course->retired_at !== null];
        })(),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 'conflict', 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR));
    exit(1);
}

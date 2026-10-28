<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Models\AwarenessProgram;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\User;
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseRetirementService;
use App\Services\CourseTargetedRemediationService;
use App\Services\LearningPathAssignmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'targeted-remediation-worker-env-');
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
[$operation, $tenantId, $actorId, $role, $fixtureJson, $readyPath, $applicationName] = array_slice($argv, 1);
$fixture = json_decode($fixtureJson, true, flags: JSON_THROW_ON_ERROR);

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [$applicationName, $tenantId, $actorId, $role]);
    $actor = User::query()->findOrFail((int) $actorId);
    file_put_contents($readyPath, 'ready');

    $result = match ($operation) {
        'remediate' => (function () use ($actor, $fixture): array {
            $row = app(CourseTargetedRemediationService::class)->assign($actor, CourseAssignment::query()->findOrFail((int) $fixture['sourceAssignmentId']), (int) $fixture['itemId'], (int) $fixture['targetCourseId'], 'Race-approved targeted learning.');

            return ['status' => 'ok', 'remediation_id' => $row->id, 'target_assignment_id' => $row->target_course_assignment_id];
        })(),
        'grant' => (function () use ($actor, $fixture): array {
            $grant = app(CourseQuizAttemptGrantService::class)->grant($actor, CourseAssignment::query()->findOrFail((int) $fixture['sourceAssignmentId']), (int) $fixture['itemId'], 'Race-approved extra attempt.');

            return ['status' => 'ok', 'grant_id' => $grant->id];
        })(),
        'direct-assign' => (function () use ($actor, $fixture): array {
            $assignment = app(CourseAssignmentService::class)->create($actor, (int) $fixture['learnerId'], (int) $fixture['targetCourseId']);

            return ['status' => 'ok', 'target_assignment_id' => $assignment->id];
        })(),
        'path-assign' => (function () use ($actor, $fixture): array {
            $assignment = app(LearningPathAssignmentService::class)->assign($actor, (int) $fixture['learnerId'], (int) $fixture['pathId'], AwarenessProgramCompletionPolicy::RequireFreshCompletion);

            return ['status' => 'ok', 'path_assignment_id' => $assignment->id, 'target_assignment_id' => $assignment->courseSnapshots()->value('course_assignment_id')];
        })(),
        'program-reconcile' => (function () use ($actor, $fixture): array {
            $program = app(AwarenessProgramService::class)->reconcile($actor, AwarenessProgram::query()->findOrFail((int) $fixture['programId']));

            return [
                'status' => 'ok',
                'program_status' => $program->status->value,
                'target_assignment_id' => $program->assignmentResolutions()->value('course_assignment_id'),
            ];
        })(),
        'retire' => (function () use ($actor, $fixture): array {
            $course = app(CourseRetirementService::class)->retire($actor, Course::query()->findOrFail((int) $fixture['targetCourseId']), 'Race retirement.');

            return ['status' => 'ok', 'retired' => $course->retired_at !== null];
        })(),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 'conflict', 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
} catch (HttpExceptionInterface $exception) {
    echo json_encode(['status' => 'conflict', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR));
    exit(1);
}
